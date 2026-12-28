<?php
/**
 * Lecture des classeurs Excel (.xlsx, .xlsm) sans bibliothèque externe.
 * Un classeur est une archive ZIP de fichiers XML : on lit le nom des feuilles, les textes partagés
 * et les cellules (valeur affichée ; pour une formule, la dernière valeur calculée par Excel).
 * Les macros (.xlsm) ne sont jamais exécutées ni même lues.
 */
declare(strict_types=1);

const XLSX_MAX_BYTES       = 10_000_000;   // fichier envoyé
const XLSX_MAX_ENTRY_BYTES = 40_000_000;   // fichier XML décompressé

/** Contenu des fichiers d'une archive ZIP dont le nom passe le filtre : [chemin => contenu]. */
function zip_entries(string $data, callable $wanted): array {
    // Extension zip si présente
    if (class_exists('ZipArchive')) {
        $tmp = tempnam(sys_get_temp_dir(), 'xl');
        file_put_contents($tmp, $data);
        $zip = new ZipArchive();
        if ($zip->open($tmp) === true) {
            $out = [];
            for ($i = 0; $i < $zip->numFiles; $i++) {
                $st = $zip->statIndex($i);
                if (!$wanted($st['name'])) continue;
                if ($st['size'] > XLSX_MAX_ENTRY_BYTES) { $zip->close(); unlink($tmp); throw new ApiError(t('import.error_size')); }
                $out[$st['name']] = (string)$zip->getFromIndex($i);
            }
            $zip->close();
            unlink($tmp);
            return $out;
        }
        unlink($tmp);
        throw new ApiError(t('import.error_xlsx'));
    }

    // Sinon : lecture du répertoire central de l'archive
    $eocd = strrpos($data, "PK\x05\x06");
    if ($eocd === false || strlen($data) < $eocd + 22) throw new ApiError(t('import.error_xlsx'));
    $e = unpack('vdisk/vcdisk/ventriesDisk/ventries/Vsize/Voffset', substr($data, $eocd + 4, 16));
    $pos = $e['offset'];
    $out = [];
    for ($n = 0; $n < $e['entries']; $n++) {
        if (substr($data, $pos, 4) !== "PK\x01\x02") throw new ApiError(t('import.error_xlsx'));
        $h = unpack('vmade/vneed/vflags/vmethod/vtime/vdate/Vcrc/Vcsize/Vusize/vnlen/velen/vclen/vdisk/viattr/Veattr/Vlocal',
                    substr($data, $pos + 4, 42));
        $name = substr($data, $pos + 46, $h['nlen']);
        $pos += 46 + $h['nlen'] + $h['elen'] + $h['clen'];
        if (!$wanted($name)) continue;
        if ($h['usize'] > XLSX_MAX_ENTRY_BYTES) throw new ApiError(t('import.error_size'));
        $l = unpack('vnlen/velen', substr($data, $h['local'] + 26, 4));
        $raw = substr($data, $h['local'] + 30 + $l['nlen'] + $l['elen'], $h['csize']);
        $content = match ($h['method']) {
            0 => $raw,
            8 => @gzinflate($raw),
            default => false,
        };
        if ($content === false) throw new ApiError(t('import.error_xlsx'));
        $out[$name] = $content;
    }
    return $out;
}

function xml_load(string $xml): SimpleXMLElement {
    $prev = libxml_use_internal_errors(true);
    $doc = simplexml_load_string($xml, SimpleXMLElement::class, LIBXML_NONET | LIBXML_COMPACT | LIBXML_PARSEHUGE);
    libxml_use_internal_errors($prev);
    if ($doc === false) throw new ApiError(t('import.error_xlsx'));
    return $doc;
}

/** « AB » → 27 (base 0 : A = 0). */
function xlsx_col(string $letters): int {
    $n = 0;
    foreach (str_split($letters) as $ch) $n = $n * 26 + (ord($ch) - 64);
    return $n - 1;
}

/** Valeur numérique écrite comme Excel l'affiche le plus souvent : 1983 et non 1983.0. */
function xlsx_number(string $v): string {
    if (!is_numeric($v)) return $v;
    $f = (float)$v;
    if (floor($f) === $f && abs($f) < 1e15) return (string)(int)$f;
    return rtrim(rtrim(sprintf('%.10F', $f), '0'), '.');
}

/**
 * Feuilles d'un classeur : [nom => [n° de ligne - 1 => [n° de colonne => texte]]], dans l'ordre du classeur.
 * $only : ne lire que ces feuilles (null = toutes).
 */
function xlsx_read(string $data, ?callable $only = null): array {
    if (strlen($data) > XLSX_MAX_BYTES) throw new ApiError(t('import.error_size'));
    if (!str_starts_with($data, "PK")) throw new ApiError(t('import.error_xlsx'));

    $files = zip_entries($data, fn($n) => in_array($n, ['xl/workbook.xml', 'xl/_rels/workbook.xml.rels', 'xl/sharedStrings.xml'], true)
                                         || preg_match('#^xl/worksheets/[^/]+\.xml$#', $n));
    if (!isset($files['xl/workbook.xml'], $files['xl/_rels/workbook.xml.rels'])) throw new ApiError(t('import.error_xlsx'));

    // Textes partagés (une cellule texte ne contient que leur numéro)
    $shared = [];
    if (isset($files['xl/sharedStrings.xml'])) {
        foreach (xml_load($files['xl/sharedStrings.xml'])->si as $si) {
            $text = '';
            if (isset($si->t)) $text = (string)$si->t;
            foreach ($si->r as $run) $text .= (string)$run->t;      // texte en plusieurs mises en forme
            $shared[] = $text;
        }
    }

    // Feuilles : nom → fichier XML
    $targets = [];
    foreach (xml_load($files['xl/_rels/workbook.xml.rels'])->Relationship as $rel) {
        $t = ltrim((string)$rel['Target'], '/');
        $targets[(string)$rel['Id']] = str_starts_with($t, 'xl/') ? $t : 'xl/' . $t;
    }
    $wb = xml_load($files['xl/workbook.xml']);
    $sheets = [];
    foreach ($wb->sheets->sheet as $s) {
        $name = (string)$s['name'];
        $rid = (string)$s->attributes('http://schemas.openxmlformats.org/officeDocument/2006/relationships')['id'];
        $path = $targets[$rid] ?? null;
        if ($path === null || !isset($files[$path])) continue;
        if ($only !== null && !$only($name)) continue;

        $rows = [];
        foreach (xml_load($files[$path])->sheetData->row as $row) {
            $r = (int)$row['r'] - 1;
            if ($r >= IMPORT_MAX_ROWS) throw new ApiError(t('import.error_rows', ['max' => IMPORT_MAX_ROWS]));
            $cells = [];
            foreach ($row->c as $c) {
                if (!preg_match('/^([A-Z]+)\d+$/', (string)$c['r'], $m)) continue;
                $type = (string)$c['t'];
                $v = (string)$c->v;
                $value = match ($type) {
                    's'         => $shared[(int)$v] ?? '',
                    'inlineStr' => (string)$c->is->t . implode('', array_map(fn($r) => (string)$r->t, iterator_to_array($c->is->r ?? [], false))),
                    'str'       => $v,                       // formule renvoyant du texte : valeur calculée
                    'b'         => $v === '1' ? 'VRAI' : 'FAUX',
                    'e'         => $v,                       // erreur Excel (#REF!…)
                    default     => xlsx_number($v),
                };
                if ($value !== '') $cells[xlsx_col($m[1])] = $value;
            }
            if ($cells) {
                $max = max(array_keys($cells));
                $rows[$r] = array_replace(array_fill(0, $max + 1, ''), $cells);
            }
        }
        $sheets[$name] = $rows;
    }
    if (!$sheets) throw new ApiError(t('import.error_xlsx'));
    return $sheets;
}

/** Fichier envoyé par le navigateur : ['name' => …, 'data' => base64] ou ['csv' => texte]. */
function uploaded_kind(array $body): string {
    if (isset($body['data'])) {
        if (!preg_match('/\.(xlsx|xlsm)$/i', (string)($body['name'] ?? ''))) throw new ApiError(t('import.error_format'));
        return 'xlsx';
    }
    return 'csv';
}

function uploaded_binary(array $body): string {
    $bin = base64_decode((string)$body['data'], true);
    if ($bin === false) throw new ApiError(t('import.error_xlsx'));
    return $bin;
}
