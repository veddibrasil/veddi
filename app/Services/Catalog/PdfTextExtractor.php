<?php

namespace App\Services\Catalog;

/**
 * Extrai texto selecionável de arquivos PDF em PHP puro (sem binários externos).
 * Suporta streams FlateDecode, ObjStm (PDF 1.5+), Form XObjects, fontes Type0/CIDFont
 * com /ToUnicode CMap (como PDFs gerados pelo Canva, Word, Google Docs e navegadores)
 * e codificações simples (WinAnsi / Latin-1 / Differences).
 */
class PdfTextExtractor
{
    private const MAX_XOBJECT_DEPTH = 4;

    public function extract(string $bytes): string
    {
        if (! str_contains(substr($bytes, 0, 1024), '%PDF-')) {
            return '';
        }

        $objects = $this->parseObjects($bytes);
        if ($objects === []) {
            return '';
        }

        $cmaps = $this->parseAllCmaps($objects);
        $fontConfigs = $this->parseFontConfigs($objects, $cmaps);
        $pageIds = $this->resolvePageObjectIds($objects);

        $pagesText = [];
        foreach ($pageIds as $pageId) {
            $pageBody = $objects[$pageId] ?? null;
            if ($pageBody === null) {
                continue;
            }

            $resources = $this->resolvePageResources($pageId, $objects);
            $contentStreams = $this->resolvePageContents($pageBody, $objects);

            $pageChunks = [];
            foreach ($contentStreams as $stream) {
                $chunk = $this->extractTextFromStream($stream, $resources, $objects, $fontConfigs, 0);
                if ($chunk !== '') {
                    $pageChunks[] = $chunk;
                }
            }

            if ($pageChunks !== []) {
                $pagesText[] = implode("\n", $pageChunks);
            }
        }

        $text = implode("\n\n", $pagesText);
        $text = preg_replace('/[^\S\r\n]+/u', ' ', $text) ?? $text;
        $text = preg_replace("/ *\n */", "\n", $text) ?? $text;
        $text = preg_replace("/\n{3,}/", "\n\n", $text) ?? $text;

        return trim($text);
    }

    /**
     * @return array<int, string>
     */
    private function parseObjects(string $bytes): array
    {
        $objects = [];

        if (preg_match_all('/(?<![\d.])(\d+)\s+\d+\s+obj\b(.*?)endobj/s', $bytes, $matches, PREG_SET_ORDER)) {
            foreach ($matches as $m) {
                $objects[(int) $m[1]] = $m[2];
            }
        }

        // PDF 1.5+: descompacta objetos armazenados dentro de /ObjStm.
        foreach (array_keys($objects) as $id) {
            $body = $objects[$id];
            if (! preg_match('/\/Type\s*\/ObjStm\b/', $body)) {
                continue;
            }

            $dict = $this->extractDictionary($body);
            $decoded = $this->decodeStream($body);
            if ($decoded === null) {
                continue;
            }

            if (! preg_match('/\/First\s+(\d+)/', $dict, $fm) || ! preg_match('/\/N\s+(\d+)/', $dict, $nm)) {
                continue;
            }

            $first = (int) $fm[1];
            $count = (int) $nm[1];
            $header = trim(substr($decoded, 0, $first));
            $tokens = preg_split('/\s+/', $header) ?: [];

            $entries = [];
            for ($i = 0; $i < $count; $i++) {
                $objNumIdx = $i * 2;
                $offsetIdx = $objNumIdx + 1;
                if (! isset($tokens[$objNumIdx], $tokens[$offsetIdx])) {
                    break;
                }
                $entries[] = [(int) $tokens[$objNumIdx], (int) $tokens[$offsetIdx]];
            }

            $total = count($entries);
            for ($i = 0; $i < $total; $i++) {
                [$objNum, $relOffset] = $entries[$i];
                $start = $first + $relOffset;
                $end = ($i + 1 < $total) ? $first + $entries[$i + 1][1] : strlen($decoded);
                if (! isset($objects[$objNum]) && $start < strlen($decoded)) {
                    $objects[$objNum] = substr($decoded, $start, max(0, $end - $start));
                }
            }
        }

        return $objects;
    }

    /**
     * @param  array<int, string>  $objects
     * @return array<int, array{bytes: int, map: array<int, string>}>
     */
    private function parseAllCmaps(array $objects): array
    {
        $cmaps = [];

        foreach ($objects as $id => $body) {
            if (! str_contains($body, 'stream')) {
                continue;
            }

            $decoded = $this->decodeStream($body);
            if ($decoded === null || (! str_contains($decoded, 'beginbfchar') && ! str_contains($decoded, 'beginbfrange'))) {
                continue;
            }

            $cmaps[$id] = $this->parseCmap($decoded);
        }

        return $cmaps;
    }

    /**
     * @return array{bytes: int, map: array<int, string>}
     */
    private function parseCmap(string $cmap): array
    {
        $codeBytes = 2;
        if (preg_match('/begincodespacerange\s*<([0-9A-Fa-f]+)>\s*<([0-9A-Fa-f]+)>/s', $cmap, $m)) {
            $codeBytes = max(1, (int) ceil(strlen($m[1]) / 2));
        }

        $map = [];

        if (preg_match_all('/beginbfchar(.*?)endbfchar/s', $cmap, $blocks)) {
            foreach ($blocks[1] as $block) {
                if (preg_match_all('/<([0-9A-Fa-f]+)>\s*<([0-9A-Fa-f]+)>/', $block, $pairs, PREG_SET_ORDER)) {
                    foreach ($pairs as $p) {
                        $src = (int) hexdec($p[1]);
                        $map[$src] = $this->hexToUtf8($p[2]);
                    }
                }
            }
        }

        if (preg_match_all('/beginbfrange(.*?)endbfrange/s', $cmap, $blocks)) {
            foreach ($blocks[1] as $block) {
                // Formato array: <start> <end> [<u1> <u2> ...]
                $remaining = preg_replace_callback(
                    '/<([0-9A-Fa-f]+)>\s*<([0-9A-Fa-f]+)>\s*\[(.*?)\]/s',
                    function (array $m) use (&$map): string {
                        $start = (int) hexdec($m[1]);
                        $end = (int) hexdec($m[2]);
                        if (preg_match_all('/<([0-9A-Fa-f]+)>/', $m[3], $vals)) {
                            foreach ($vals[1] as $idx => $hex) {
                                $code = $start + $idx;
                                if ($code > $end) {
                                    break;
                                }
                                $map[$code] = $this->hexToUtf8($hex);
                            }
                        }

                        return '';
                    },
                    $block
                ) ?? $block;

                // Formato sequencial: <start> <end> <dstStart>
                if (preg_match_all('/<([0-9A-Fa-f]+)>\s*<([0-9A-Fa-f]+)>\s*<([0-9A-Fa-f]+)>/', $remaining, $ranges, PREG_SET_ORDER)) {
                    foreach ($ranges as $r) {
                        $start = (int) hexdec($r[1]);
                        $end = (int) hexdec($r[2]);
                        $dstStart = (int) hexdec($r[3]);
                        $span = min($end - $start, 4096);
                        for ($i = 0; $i <= $span; $i++) {
                            $codePoint = $dstStart + $i;
                            $map[$start + $i] = $this->codePointToUtf8($codePoint);
                        }
                    }
                }
            }
        }

        return ['bytes' => $codeBytes, 'map' => $map];
    }

    /**
     * @param  array<int, string>  $objects
     * @param  array<int, array{bytes: int, map: array<int, string>}>  $cmaps
     * @return array<int, array{bytes: int, map: array<int, string>, encoding: string, differences: array<int, string>}>
     */
    private function parseFontConfigs(array $objects, array $cmaps): array
    {
        $configs = [];

        foreach ($objects as $id => $body) {
            if (! preg_match('/\/Type\s*\/Font\b/', $body) && ! str_contains($body, '/ToUnicode')) {
                continue;
            }

            $cmap = ['bytes' => 1, 'map' => []];
            if (preg_match('/\/ToUnicode\s+(\d+)\s+\d+\s+R/', $body, $m)) {
                $cmapId = (int) $m[1];
                if (isset($cmaps[$cmapId])) {
                    $cmap = $cmaps[$cmapId];
                }
            } elseif (preg_match('/\/Encoding\s*\/Identity-[HV]\b/', $body)) {
                $cmap['bytes'] = 2;
            }

            $encoding = 'WinAnsiEncoding';
            $differences = [];

            if (preg_match('/\/Encoding\s*\/([A-Za-z0-9_-]+)/', $body, $em)) {
                $encoding = $em[1];
            } elseif (preg_match('/\/Encoding\s+(\d+)\s+\d+\s+R/', $body, $em)) {
                $encObj = $objects[(int) $em[1]] ?? '';
                if (preg_match('/\/BaseEncoding\s*\/([A-Za-z0-9_-]+)/', $encObj, $bm)) {
                    $encoding = $bm[1];
                }
                $differences = $this->parseEncodingDifferences($encObj);
            }

            $configs[$id] = [
                'bytes' => $cmap['bytes'],
                'map' => $cmap['map'],
                'encoding' => $encoding,
                'differences' => $differences,
            ];
        }

        return $configs;
    }

    /**
     * @param  array<int, string>  $objects
     * @return list<int>
     */
    private function resolvePageObjectIds(array $objects): array
    {
        // Localiza a árvore /Pages a partir do /Catalog para preservar a ordem exata das páginas.
        foreach ($objects as $body) {
            if (preg_match('/\/Type\s*\/Catalog\b/', $body) && preg_match('/\/Pages\s+(\d+)\s+\d+\s+R/', $body, $m)) {
                $visited = [];
                $pages = $this->collectPagesFromTree((int) $m[1], $objects, $visited);
                if ($pages !== []) {
                    return $pages;
                }
            }
        }

        // Fallback: varre todos os objetos /Type /Page na ordem em que aparecem.
        $pages = [];
        foreach ($objects as $id => $body) {
            if (preg_match('/\/Type\s*\/Page\b(?!s)/', $body)) {
                $pages[] = $id;
            }
        }

        return $pages;
    }

    /**
     * @param  array<int, string>  $objects
     * @param  array<int, bool>  $visited
     * @return list<int>
     */
    private function collectPagesFromTree(int $nodeId, array $objects, array &$visited): array
    {
        if (isset($visited[$nodeId]) || ! isset($objects[$nodeId])) {
            return [];
        }
        $visited[$nodeId] = true;
        $body = $objects[$nodeId];

        if (preg_match('/\/Type\s*\/Page\b(?!s)/', $body)) {
            return [$nodeId];
        }

        if (! preg_match('/\/Kids\s*\[(.*?)\]/s', $body, $m)) {
            return [];
        }

        $pages = [];
        if (preg_match_all('/(\d+)\s+\d+\s+R/', $m[1], $refs)) {
            foreach ($refs[1] as $kidId) {
                array_push($pages, ...$this->collectPagesFromTree((int) $kidId, $objects, $visited));
            }
        }

        return $pages;
    }

    /**
     * @param  array<int, string>  $objects
     * @return array{fonts: array<string, int>, xobjects: array<string, int>}
     */
    private function resolvePageResources(int $pageId, array $objects): array
    {
        $fonts = [];
        $xobjects = [];

        $currentId = $pageId;
        $guard = 0;
        while ($currentId !== null && $guard++ < 10 && isset($objects[$currentId])) {
            $body = $objects[$currentId];
            $res = $this->parseResourcesFromObject($body, $objects);
            $fonts += $res['fonts'];
            $xobjects += $res['xobjects'];

            if (preg_match('/\/Parent\s+(\d+)\s+\d+\s+R/', $body, $pm)) {
                $currentId = (int) $pm[1];
            } else {
                $currentId = null;
            }
        }

        return ['fonts' => $fonts, 'xobjects' => $xobjects];
    }

    /**
     * @param  array<int, string>  $objects
     * @return array{fonts: array<string, int>, xobjects: array<string, int>}
     */
    private function parseResourcesFromObject(string $body, array $objects): array
    {
        $resDict = null;

        if (preg_match('/\/Resources\s+(\d+)\s+\d+\s+R/', $body, $rm)) {
            $resDict = $objects[(int) $rm[1]] ?? null;
        } elseif (($pos = strpos($body, '/Resources')) !== false) {
            $dictPos = strpos($body, '<<', $pos);
            if ($dictPos !== false) {
                $resDict = $this->extractBalancedDict($body, $dictPos);
            }
        }

        if ($resDict === null) {
            return ['fonts' => [], 'xobjects' => []];
        }

        return [
            'fonts' => $this->parseRefMap($resDict, '/Font', $objects),
            'xobjects' => $this->parseRefMap($resDict, '/XObject', $objects),
        ];
    }

    /**
     * @param  array<int, string>  $objects
     * @return array<string, int>
     */
    private function parseRefMap(string $resDict, string $key, array $objects): array
    {
        $subDict = null;
        if (preg_match('/'.preg_quote($key, '/').'\s+(\d+)\s+\d+\s+R/', $resDict, $m)) {
            $subDict = $objects[(int) $m[1]] ?? null;
        } elseif (($pos = strpos($resDict, $key)) !== false) {
            $dictPos = strpos($resDict, '<<', $pos);
            if ($dictPos !== false) {
                $subDict = $this->extractBalancedDict($resDict, $dictPos);
            }
        }

        if ($subDict === null) {
            return [];
        }

        $map = [];
        if (preg_match_all('/\/([A-Za-z0-9_.+-]+)\s+(\d+)\s+\d+\s+R/', $subDict, $matches, PREG_SET_ORDER)) {
            foreach ($matches as $m) {
                $map[$m[1]] = (int) $m[2];
            }
        }

        return $map;
    }

    /**
     * @param  array<int, string>  $objects
     * @return list<string>
     */
    private function resolvePageContents(string $pageBody, array $objects): array
    {
        $ids = [];
        if (preg_match('/\/Contents\s+(\d+)\s+\d+\s+R/', $pageBody, $m)) {
            $ids[] = (int) $m[1];
        } elseif (preg_match('/\/Contents\s*\[(.*?)\]/s', $pageBody, $m)) {
            if (preg_match_all('/(\d+)\s+\d+\s+R/', $m[1], $refs)) {
                foreach ($refs[1] as $refId) {
                    $ids[] = (int) $refId;
                }
            }
        }

        $streams = [];
        foreach ($ids as $id) {
            if (! isset($objects[$id])) {
                continue;
            }
            $decoded = $this->decodeStream($objects[$id]);
            if ($decoded !== null && $decoded !== '') {
                $streams[] = $decoded;
            }
        }

        return $streams;
    }

    /**
     * @param  array{fonts: array<string, int>, xobjects: array<string, int>}  $resources
     * @param  array<int, string>  $objects
     * @param  array<int, array{bytes: int, map: array<int, string>, encoding: string, differences: array<int, string>}>  $fontConfigs
     */
    private function extractTextFromStream(string $stream, array $resources, array $objects, array $fontConfigs, int $depth): string
    {
        $lines = [];
        $currentLine = '';
        $inText = false;
        $currentFont = null;
        $ctm = [1.0, 0.0, 0.0, 1.0, 0.0, 0.0];
        $ctmStack = [];
        $tmX = 0.0;
        $tmY = 0.0;
        $lastPageY = null;
        $lastCtmSig = null;

        $tokens = $this->tokenizeContentStream($stream);
        $operands = [];

        $flushLine = static function () use (&$lines, &$currentLine): void {
            if (trim($currentLine) !== '') {
                $lines[] = trim($currentLine);
            }
            $currentLine = '';
        };

        foreach ($tokens as $tok) {
            if ($tok['type'] !== 'op') {
                $operands[] = $tok;

                continue;
            }

            $op = $tok['val'];

            switch ($op) {
                case 'q':
                    $ctmStack[] = $ctm;
                    break;

                case 'Q':
                    if ($ctmStack !== []) {
                        $ctm = array_pop($ctmStack);
                    }
                    break;

                case 'cm':
                    if (count($operands) >= 6) {
                        $n = count($operands);
                        $m = [
                            (float) $operands[$n - 6]['val'],
                            (float) $operands[$n - 5]['val'],
                            (float) $operands[$n - 4]['val'],
                            (float) $operands[$n - 3]['val'],
                            (float) $operands[$n - 2]['val'],
                            (float) $operands[$n - 1]['val'],
                        ];
                        $ctm = $this->multiplyMatrix($m, $ctm);
                    }
                    break;

                case 'BT':
                    $inText = true;
                    $tmX = 0.0;
                    $tmY = 0.0;
                    $ctmSig = sprintf('%.2f:%.2f', $ctm[4], $ctm[5]);
                    if ($lastCtmSig !== null && $lastCtmSig !== $ctmSig) {
                        $flushLine();
                        $lastPageY = null;
                    }
                    $lastCtmSig = $ctmSig;
                    break;

                case 'ET':
                    $inText = false;
                    break;

                case 'Tf':
                    if (count($operands) >= 2 && $operands[count($operands) - 2]['type'] === 'name') {
                        $currentFont = $operands[count($operands) - 2]['val'];
                    }
                    break;

                case 'Td':
                case 'TD':
                    if ($inText && count($operands) >= 2) {
                        $dy = (float) ($operands[count($operands) - 1]['val'] ?? 0);
                        $dx = (float) ($operands[count($operands) - 2]['val'] ?? 0);
                        $tmX += $dx;
                        $tmY += $dy;
                        $pageY = $ctm[1] * $tmX + $ctm[3] * $tmY + $ctm[5];
                        if ($lastPageY !== null && abs($pageY - $lastPageY) > 1.5) {
                            $flushLine();
                        } elseif (abs($dy) > 1.0) {
                            $flushLine();
                        } elseif ($dx > 200.0 && $currentLine !== '' && ! str_ends_with($currentLine, ' ')) {
                            $currentLine .= ' ';
                        }
                        $lastPageY = $pageY;
                    }
                    break;

                case 'Tm':
                    if ($inText && count($operands) >= 6) {
                        $tmX = (float) ($operands[count($operands) - 2]['val'] ?? 0);
                        $tmY = (float) ($operands[count($operands) - 1]['val'] ?? 0);
                        $pageY = $ctm[1] * $tmX + $ctm[3] * $tmY + $ctm[5];
                        if ($lastPageY !== null && abs($pageY - $lastPageY) > 2.5) {
                            $flushLine();
                        }
                        $lastPageY = $pageY;
                    }
                    break;

                case 'T*':
                    if ($inText) {
                        $flushLine();
                    }
                    break;

                case 'Tj':
                    if ($inText && $operands !== []) {
                        $last = $operands[count($operands) - 1];
                        if ($last['type'] === 'str' || $last['type'] === 'hex') {
                            $currentLine .= $this->decodePdfToken($last, $currentFont, $resources['fonts'], $fontConfigs);
                        }
                    }
                    break;

                case "'":
                case '"':
                    if ($inText && $operands !== []) {
                        $flushLine();
                        $last = $operands[count($operands) - 1];
                        if ($last['type'] === 'str' || $last['type'] === 'hex') {
                            $currentLine .= $this->decodePdfToken($last, $currentFont, $resources['fonts'], $fontConfigs);
                        }
                    }
                    break;

                case 'TJ':
                    if ($inText && $operands !== []) {
                        $last = $operands[count($operands) - 1];
                        if ($last['type'] === 'array') {
                            foreach ($last['val'] as $item) {
                                if ($item['type'] === 'str' || $item['type'] === 'hex') {
                                    $currentLine .= $this->decodePdfToken($item, $currentFont, $resources['fonts'], $fontConfigs);
                                } elseif ($item['type'] === 'num' && (float) $item['val'] <= -180.0 && $currentLine !== '' && ! str_ends_with($currentLine, ' ')) {
                                    $currentLine .= ' ';
                                }
                            }
                        }
                    }
                    break;

                case 'Do':
                    if ($depth < self::MAX_XOBJECT_DEPTH && $operands !== []) {
                        $last = $operands[count($operands) - 1];
                        if ($last['type'] === 'name' && isset($resources['xobjects'][$last['val']])) {
                            $xObjId = $resources['xobjects'][$last['val']];
                            $xBody = $objects[$xObjId] ?? '';
                            if (preg_match('/\/Subtype\s*\/Form\b/', $xBody)) {
                                $xStream = $this->decodeStream($xBody);
                                if ($xStream !== null && $xStream !== '') {
                                    $flushLine();
                                    $lastPageY = null;
                                    $xRes = $this->parseResourcesFromObject($xBody, $objects);
                                    $merged = [
                                        'fonts' => $xRes['fonts'] + $resources['fonts'],
                                        'xobjects' => $xRes['xobjects'] + $resources['xobjects'],
                                    ];
                                    $sub = $this->extractTextFromStream($xStream, $merged, $objects, $fontConfigs, $depth + 1);
                                    if ($sub !== '') {
                                        $lines[] = $sub;
                                    }
                                }
                            }
                        }
                    }
                    break;
            }

            $operands = [];
        }

        $flushLine();

        return implode("\n", $lines);
    }

    /**
     * @param  array{0: float, 1: float, 2: float, 3: float, 4: float, 5: float}  $m1
     * @param  array{0: float, 1: float, 2: float, 3: float, 4: float, 5: float}  $m2
     * @return array{0: float, 1: float, 2: float, 3: float, 4: float, 5: float}
     */
    private function multiplyMatrix(array $m1, array $m2): array
    {
        return [
            $m1[0] * $m2[0] + $m1[1] * $m2[2],
            $m1[0] * $m2[1] + $m1[1] * $m2[3],
            $m1[2] * $m2[0] + $m1[3] * $m2[2],
            $m1[2] * $m2[1] + $m1[3] * $m2[3],
            $m1[4] * $m2[0] + $m1[5] * $m2[2] + $m2[4],
            $m1[4] * $m2[1] + $m1[5] * $m2[3] + $m2[5],
        ];
    }

    /**
     * @param  array{type: string, val: string}  $token
     * @param  array<string, int>  $pageFonts
     * @param  array<int, array{bytes: int, map: array<int, string>, encoding: string, differences: array<int, string>}>  $fontConfigs
     */
    private function decodePdfToken(array $token, ?string $fontName, array $pageFonts, array $fontConfigs): string
    {
        $rawBytes = $token['type'] === 'hex'
            ? $this->hexStringToBytes($token['val'])
            : $token['val'];

        if ($rawBytes === '') {
            return '';
        }

        $fontId = $fontName !== null ? ($pageFonts[$fontName] ?? null) : null;
        $config = $fontId !== null ? ($fontConfigs[$fontId] ?? null) : null;

        if ($config !== null && $config['map'] !== []) {
            $step = $config['bytes'];
            $len = strlen($rawBytes);
            $out = '';

            for ($i = 0; $i < $len; $i += $step) {
                if ($step === 2 && $i + 1 < $len) {
                    $code = (ord($rawBytes[$i]) << 8) | ord($rawBytes[$i + 1]);
                } else {
                    $code = ord($rawBytes[$i]);
                }

                if (isset($config['map'][$code])) {
                    $out .= $config['map'][$code];
                } elseif ($code >= 32 && $code <= 126) {
                    $out .= chr($code);
                }
            }

            return $out;
        }

        // Fonte sem ToUnicode: aplica Differences e depois WinAnsi/Windows-1252.
        if ($config !== null && $config['differences'] !== []) {
            $out = '';
            $len = strlen($rawBytes);
            for ($i = 0; $i < $len; $i++) {
                $byte = ord($rawBytes[$i]);
                if (isset($config['differences'][$byte])) {
                    $out .= $config['differences'][$byte];
                } else {
                    $out .= $this->winAnsiByteToUtf8($byte);
                }
            }

            return $out;
        }

        // UTF-16BE BOM
        if (str_starts_with($rawBytes, "\xFE\xFF")) {
            return (string) @mb_convert_encoding(substr($rawBytes, 2), 'UTF-8', 'UTF-16BE');
        }

        return (string) @mb_convert_encoding($rawBytes, 'UTF-8', 'Windows-1252');
    }

    /**
     * Tokeniza um content stream PDF em strings literais, hex, arrays, nomes, números e operadores.
     *
     * @return list<array{type: string, val: mixed}>
     */
    private function tokenizeContentStream(string $stream): array
    {
        $tokens = [];
        $len = strlen($stream);
        $i = 0;

        while ($i < $len) {
            $ch = $stream[$i];

            // Espaços em branco
            if ($ch === ' ' || $ch === "\t" || $ch === "\r" || $ch === "\n" || $ch === "\f" || $ch === "\0") {
                $i++;

                continue;
            }

            // Comentário PDF até fim da linha
            if ($ch === '%') {
                while ($i < $len && $stream[$i] !== "\n" && $stream[$i] !== "\r") {
                    $i++;
                }

                continue;
            }

            // String literal (...)
            if ($ch === '(') {
                [$str, $i] = $this->readLiteralString($stream, $i, $len);
                $tokens[] = ['type' => 'str', 'val' => $str];

                continue;
            }

            // Dicionário inline << ... >>: pula
            if ($ch === '<' && $i + 1 < $len && $stream[$i + 1] === '<') {
                $depth = 1;
                $i += 2;
                while ($i < $len && $depth > 0) {
                    if ($stream[$i] === '<' && $i + 1 < $len && $stream[$i + 1] === '<') {
                        $depth++;
                        $i += 2;
                    } elseif ($stream[$i] === '>' && $i + 1 < $len && $stream[$i + 1] === '>') {
                        $depth--;
                        $i += 2;
                    } else {
                        $i++;
                    }
                }

                continue;
            }

            // String hexadecimal <...>
            if ($ch === '<') {
                $end = strpos($stream, '>', $i + 1);
                if ($end === false) {
                    break;
                }
                $hex = preg_replace('/\s+/', '', substr($stream, $i + 1, $end - $i - 1)) ?? '';
                $tokens[] = ['type' => 'hex', 'val' => $hex];
                $i = $end + 1;

                continue;
            }

            // Array [...]
            if ($ch === '[') {
                [$arr, $i] = $this->readArray($stream, $i, $len);
                $tokens[] = ['type' => 'array', 'val' => $arr];

                continue;
            }

            // Nome /Foo
            if ($ch === '/') {
                $start = ++$i;
                while ($i < $len && ! str_contains(" \t\r\n\f\0()<>[]{}/%", $stream[$i])) {
                    $i++;
                }
                $tokens[] = ['type' => 'name', 'val' => substr($stream, $start, $i - $start)];

                continue;
            }

            // Número ou operador
            $start = $i;
            while ($i < $len && ! str_contains(" \t\r\n\f\0()<>[]{}/%", $stream[$i])) {
                $i++;
            }
            $word = substr($stream, $start, $i - $start);
            if ($word === '') {
                $i++;

                continue;
            }

            if (preg_match('/^[+-]?(?:\d+\.?\d*|\.\d+)$/', $word)) {
                $tokens[] = ['type' => 'num', 'val' => $word];
            } else {
                $tokens[] = ['type' => 'op', 'val' => $word];
            }
        }

        return $tokens;
    }

    /**
     * @return array{0: string, 1: int}
     */
    private function readLiteralString(string $stream, int $i, int $len): array
    {
        $i++; // pula '('
        $depth = 1;
        $out = '';

        while ($i < $len && $depth > 0) {
            $c = $stream[$i];

            if ($c === '\\') {
                $i++;
                if ($i >= $len) {
                    break;
                }
                $next = $stream[$i];
                if ($next === "\r") {
                    $i++;
                    if ($i < $len && $stream[$i] === "\n") {
                        $i++;
                    }
                } elseif ($next === "\n") {
                    $i++;
                } elseif ($next >= '0' && $next <= '7') {
                    $oct = $next;
                    $i++;
                    for ($k = 0; $k < 2 && $i < $len && $stream[$i] >= '0' && $stream[$i] <= '7'; $k++) {
                        $oct .= $stream[$i++];
                    }
                    $out .= chr(octdec($oct) & 0xFF);
                } else {
                    $out .= match ($next) {
                        'n' => "\n",
                        'r' => "\r",
                        't' => "\t",
                        'b' => "\x08",
                        'f' => "\f",
                        default => $next,
                    };
                    $i++;
                }

                continue;
            }

            if ($c === '(') {
                $depth++;
                $out .= '(';
                $i++;
            } elseif ($c === ')') {
                $depth--;
                if ($depth > 0) {
                    $out .= ')';
                }
                $i++;
            } else {
                $out .= $c;
                $i++;
            }
        }

        return [$out, $i];
    }

    /**
     * @return array{0: list<array{type: string, val: string}>, 1: int}
     */
    private function readArray(string $stream, int $i, int $len): array
    {
        $i++; // pula '['
        $items = [];

        while ($i < $len) {
            $c = $stream[$i];
            if ($c === ']') {
                $i++;
                break;
            }
            if ($c === ' ' || $c === "\t" || $c === "\r" || $c === "\n" || $c === "\f") {
                $i++;

                continue;
            }
            if ($c === '(') {
                [$str, $i] = $this->readLiteralString($stream, $i, $len);
                $items[] = ['type' => 'str', 'val' => $str];

                continue;
            }
            if ($c === '<') {
                $end = strpos($stream, '>', $i + 1);
                if ($end === false) {
                    break;
                }
                $hex = preg_replace('/\s+/', '', substr($stream, $i + 1, $end - $i - 1)) ?? '';
                $items[] = ['type' => 'hex', 'val' => $hex];
                $i = $end + 1;

                continue;
            }
            $start = $i;
            while ($i < $len && ! str_contains(" \t\r\n\f()<>[]/%", $stream[$i])) {
                $i++;
            }
            $word = substr($stream, $start, $i - $start);
            if ($word !== '' && preg_match('/^[+-]?(?:\d+\.?\d*|\.\d+)$/', $word)) {
                $items[] = ['type' => 'num', 'val' => $word];
            } elseif ($word === '') {
                $i++;
            }
        }

        return [$items, $i];
    }

    private function extractDictionary(string $objectBody): string
    {
        $streamPos = strpos($objectBody, 'stream');

        return $streamPos !== false ? substr($objectBody, 0, $streamPos) : $objectBody;
    }

    private function extractBalancedDict(string $text, int $startPos): ?string
    {
        $len = strlen($text);
        $depth = 0;
        $i = $startPos;

        while ($i + 1 < $len) {
            if ($text[$i] === '<' && $text[$i + 1] === '<') {
                $depth++;
                $i += 2;
            } elseif ($text[$i] === '>' && $text[$i + 1] === '>') {
                $depth--;
                $i += 2;
                if ($depth === 0) {
                    return substr($text, $startPos, $i - $startPos);
                }
            } else {
                $i++;
            }
        }

        return null;
    }

    private function decodeStream(string $objectBody): ?string
    {
        if (! preg_match('/stream(?:\r\n|\n|\r)(.*?)(?:\r\n|\n|\r)?endstream/s', $objectBody, $m)) {
            return null;
        }

        $dict = $this->extractDictionary($objectBody);
        $raw = $m[1];

        // Ignora streams de imagem (JPEG/JPX/CCITT)
        if (preg_match('/\/Filter\s*(?:\[[^\]]*)?\/(?:DCTDecode|JPXDecode|CCITTFaxDecode|JBIG2Decode)\b/', $dict)) {
            return null;
        }

        if (preg_match('/\/Filter\s*(?:\[[^\]]*)?\/FlateDecode\b/', $dict)) {
            $inflated = @gzuncompress($raw);
            if ($inflated === false) {
                $inflated = @gzinflate($raw);
            }
            if ($inflated === false && strlen($raw) > 2) {
                $inflated = @gzinflate(substr($raw, 2));
            }
            if ($inflated === false) {
                return null;
            }
            $raw = $inflated;
        } elseif (preg_match('/\/Filter\s*\/ASCIIHexDecode\b/', $dict)) {
            $hex = preg_replace('/[^0-9A-Fa-f]/', '', $raw) ?? '';
            $raw = $this->hexStringToBytes($hex);
        }

        // PNG Predictor (comum em ObjStm de PDFs 1.5+)
        if (preg_match('/\/Predictor\s+(\d+)/', $dict, $pm) && (int) $pm[1] >= 10) {
            $columns = preg_match('/\/Columns\s+(\d+)/', $dict, $cm) ? (int) $cm[1] : 1;
            $raw = $this->unapplyPngPredictor($raw, max(1, $columns));
        }

        return $raw;
    }

    private function unapplyPngPredictor(string $data, int $columns): string
    {
        $rowSize = $columns + 1;
        $len = strlen($data);
        $out = '';
        $prevRow = str_repeat("\0", $columns);

        for ($offset = 0; $offset + $rowSize <= $len; $offset += $rowSize) {
            $filter = ord($data[$offset]);
            $row = substr($data, $offset + 1, $columns);
            $decodedRow = '';

            for ($i = 0; $i < $columns; $i++) {
                $cur = ord($row[$i]);
                $left = $i > 0 ? ord($decodedRow[$i - 1]) : 0;
                $up = ord($prevRow[$i]);
                $upLeft = $i > 0 ? ord($prevRow[$i - 1]) : 0;

                $val = match ($filter) {
                    1 => ($cur + $left) & 0xFF,
                    2 => ($cur + $up) & 0xFF,
                    3 => ($cur + (($left + $up) >> 1)) & 0xFF,
                    4 => ($cur + $this->paeth($left, $up, $upLeft)) & 0xFF,
                    default => $cur,
                };
                $decodedRow .= chr($val);
            }

            $out .= $decodedRow;
            $prevRow = $decodedRow;
        }

        return $out;
    }

    private function paeth(int $a, int $b, int $c): int
    {
        $p = $a + $b - $c;
        $pa = abs($p - $a);
        $pb = abs($p - $b);
        $pc = abs($p - $c);

        if ($pa <= $pb && $pa <= $pc) {
            return $a;
        }

        return $pb <= $pc ? $b : $c;
    }

    private function hexStringToBytes(string $hex): string
    {
        if (strlen($hex) % 2 !== 0) {
            $hex .= '0';
        }

        return (string) @hex2bin($hex);
    }

    private function hexToUtf8(string $hex): string
    {
        if (strlen($hex) === 2) {
            return $this->codePointToUtf8((int) hexdec($hex));
        }

        if (strlen($hex) % 4 !== 0) {
            $hex = str_pad($hex, (int) (ceil(strlen($hex) / 4) * 4), '0', STR_PAD_LEFT);
        }

        $bin = @hex2bin($hex);
        if ($bin === false) {
            return '';
        }

        return (string) @mb_convert_encoding($bin, 'UTF-8', 'UTF-16BE');
    }

    private function codePointToUtf8(int $codePoint): string
    {
        if ($codePoint <= 0 || $codePoint > 0x10FFFF) {
            return '';
        }

        return mb_chr($codePoint, 'UTF-8');
    }

    private function winAnsiByteToUtf8(int $byte): string
    {
        return (string) @mb_convert_encoding(chr($byte), 'UTF-8', 'Windows-1252');
    }

    /**
     * @return array<int, string>
     */
    private function parseEncodingDifferences(string $encObj): array
    {
        if (! preg_match('/\/Differences\s*\[(.*?)\]/s', $encObj, $m)) {
            return [];
        }

        static $glyphs = [
            'space' => ' ', 'exclam' => '!', 'quotedbl' => '"', 'numbersign' => '#', 'dollar' => '$',
            'percent' => '%', 'ampersand' => '&', 'quotesingle' => "'", 'parenleft' => '(', 'parenright' => ')',
            'asterisk' => '*', 'plus' => '+', 'comma' => ',', 'hyphen' => '-', 'period' => '.', 'slash' => '/',
            'colon' => ':', 'semicolon' => ';', 'less' => '<', 'equal' => '=', 'greater' => '>', 'question' => '?',
            'at' => '@', 'endash' => '–', 'emdash' => '—', 'bullet' => '•',
            'Agrave' => 'À', 'Aacute' => 'Á', 'Acircumflex' => 'Â', 'Atilde' => 'Ã', 'Ccedilla' => 'Ç',
            'Egrave' => 'È', 'Eacute' => 'É', 'Ecircumflex' => 'Ê', 'Iacute' => 'Í', 'Oacute' => 'Ó',
            'Ocircumflex' => 'Ô', 'Otilde' => 'Õ', 'Uacute' => 'Ú',
            'agrave' => 'à', 'aacute' => 'á', 'acircumflex' => 'â', 'atilde' => 'ã', 'ccedilla' => 'ç',
            'egrave' => 'è', 'eacute' => 'é', 'ecircumflex' => 'ê', 'iacute' => 'í', 'oacute' => 'ó',
            'ocircumflex' => 'ô', 'otilde' => 'õ', 'uacute' => 'ú',
        ];

        $map = [];
        $code = 0;
        if (preg_match_all('/(\d+|\/[A-Za-z0-9_.]+)/', $m[1], $tokens)) {
            foreach ($tokens[1] as $tok) {
                if ($tok[0] === '/') {
                    $name = substr($tok, 1);
                    if (isset($glyphs[$name])) {
                        $map[$code] = $glyphs[$name];
                    } elseif (strlen($name) === 1) {
                        $map[$code] = $name;
                    }
                    $code++;
                } else {
                    $code = (int) $tok;
                }
            }
        }

        return $map;
    }
}
