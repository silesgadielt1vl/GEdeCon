<?php
/**
 * Generador nativo de libros Excel (.xlsx - Office Open XML) en PHP puro.
 * No requiere ZipArchive ni dependencias externas (usa gzdeflate + crc32 nativos de PHP).
 * Genera archivos .xlsx reales con múltiples hojas, encabezados con color, bordes,
 * filas cebradas, tipos numéricos nativos, ancho automático de columnas y autofiltro.
 */

if (!function_exists('gedeconXlsxEsc')) {
    function gedeconXlsxEsc($valor): string
    {
        $s = (string)($valor ?? '');
        $s = preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F]/u', '', $s) ?? '';
        return htmlspecialchars($s, ENT_XML1 | ENT_QUOTES, 'UTF-8');
    }
}

if (!function_exists('gedeconXlsxCol')) {
    /**
     * Convierte índice 1-based (1 -> A, 2 -> B, ..., 27 -> AA) a letra de columna Excel.
     */
    function gedeconXlsxCol(int $indice): string
    {
        $col = '';
        while ($indice > 0) {
            $rem = ($indice - 1) % 26;
            $col = chr(65 + $rem) . $col;
            $indice = (int)(($indice - 1) / 26);
        }
        return $col;
    }
}

if (!function_exists('gedeconCrearZipBinario')) {
    /**
     * Construye un archivo ZIP válido (PKZIP 2.0) en memoria.
     * @param array<string, string> $entradas Mapa ruta_en_zip => contenido_binario
     */
    function gedeconCrearZipBinario(array $entradas): string
    {
        $dataSeg = '';
        $centralDir = '';
        $offset = 0;
        $count = 0;

        $ahora = getdate();
        $dosTime = (($ahora['hours'] << 11) | ($ahora['minutes'] << 5) | ($ahora['seconds'] >> 1)) & 0xFFFF;
        $dosDate = ((max(1980, $ahora['year']) - 1980) << 9) | ($ahora['mon'] << 5) | $ahora['mday'];

        $usarDeflate = function_exists('gzdeflate');

        foreach ($entradas as $nombre => $contenido) {
            $nombreNorm = str_replace('\\', '/', ltrim((string)$nombre, '/'));
            $uncompLen = strlen($contenido);
            $crc = crc32($contenido);

            if ($usarDeflate) {
                $comp = gzdeflate($contenido, 6);
                if ($comp === false) {
                    $comp = $contenido;
                    $metodo = 0;
                } else {
                    $metodo = 8;
                }
            } else {
                $comp = $contenido;
                $metodo = 0;
            }
            $compLen = strlen($comp);
            $nameLen = strlen($nombreNorm);

            // Local File Header (0x04034b50), flag 0x0800 = nombres UTF-8
            $localHdr = pack(
                'VvvvvvVVVvv',
                0x04034b50,
                20,
                0x0800,
                $metodo,
                $dosTime,
                $dosDate,
                $crc,
                $compLen,
                $uncompLen,
                $nameLen,
                0
            );
            $dataSeg .= $localHdr . $nombreNorm . $comp;

            // Central Directory Header (0x02014b50)
            $cdHdr = pack(
                'VvvvvvvVVVvvvvvVV',
                0x02014b50,
                20,
                20,
                0x0800,
                $metodo,
                $dosTime,
                $dosDate,
                $crc,
                $compLen,
                $uncompLen,
                $nameLen,
                0,
                0,
                0,
                0,
                0,
                $offset
            );
            $centralDir .= $cdHdr . $nombreNorm;

            $offset += strlen($localHdr) + $nameLen + $compLen;
            $count++;
        }

        // End of Central Directory Record (0x06054b50)
        $eocd = pack(
            'VvvvvVVv',
            0x06054b50,
            0,
            0,
            $count,
            $count,
            strlen($centralDir),
            $offset,
            0
        );

        return $dataSeg . $centralDir . $eocd;
    }
}

if (!function_exists('gedeconXlsxStylesXml')) {
    /**
     * Estilos OOXML compatibles con Excel / LibreOffice / Google Sheets.
     * Índices de estilo (atributo `s`):
     *   0  = Texto cuerpo normal
     *   1  = Banner título principal (blanco negrita sobre índigo oscuro)
     *   2  = Subtítulo / metadatos (cursiva sobre índigo suave)
     *   3  = Título de sección / etiqueta KPI (negrita sobre gris claro)
     *   4  = Encabezado de columna (blanco negrita sobre índigo, centrado)
     *   5  = Texto cuerpo zebra (fila par)
     *   6  = Decimal 0.00 cuerpo normal (derecha)
     *   7  = Decimal 0.00 zebra (derecha)
     *   8  = Badge riesgo / peligro (rojo)
     *   9  = Badge advertencia (ámbar)
     *   10 = Badge OK / en condiciones (verde)
     *   11 = Entero 0 cuerpo normal (centrado)
     *   12 = Entero 0 zebra (centrado)
     *   13 = Texto centrado cuerpo normal
     *   14 = Texto centrado zebra
     *   15 = Valor KPI destacado (negrita)
     */
    function gedeconXlsxStylesXml(): string
    {
        return '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>' . "\n"
            . '<styleSheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main">'
            . '<numFmts count="1">'
            . '<numFmt numFmtId="164" formatCode="0.00"/>'
            . '</numFmts>'
            . '<fonts count="7">'
            . '<font><sz val="11"/><color rgb="FF1E293B"/><name val="Calibri"/></font>'                     // 0: cuerpo
            . '<font><b/><sz val="14"/><color rgb="FFFFFFFF"/><name val="Calibri"/></font>'                 // 1: título banner
            . '<font><i/><sz val="10"/><color rgb="FF334155"/><name val="Calibri"/></font>'                 // 2: subtítulo
            . '<font><b/><sz val="11"/><color rgb="FF1E293B"/><name val="Calibri"/></font>'                 // 3: sección/KPI
            . '<font><b/><sz val="11"/><color rgb="FFFFFFFF"/><name val="Calibri"/></font>'                 // 4: th tabla
            . '<font><b/><sz val="10"/><color rgb="FF991B1B"/><name val="Calibri"/></font>'                 // 5: riesgo
            . '<font><b/><sz val="10"/><color rgb="FF166534"/><name val="Calibri"/></font>'                 // 6: ok
            . '</fonts>'
            . '<fills count="10">'
            . '<fill><patternFill patternType="none"/></fill>'                                              // 0: obligatorio OOXML
            . '<fill><patternFill patternType="gray125"/></fill>'                                           // 1: obligatorio OOXML
            . '<fill><patternFill patternType="solid"><fgColor rgb="FF312E81"/></patternFill></fill>'       // 2: banner
            . '<fill><patternFill patternType="solid"><fgColor rgb="FFEEF2FF"/></patternFill></fill>'       // 3: subtítulo
            . '<fill><patternFill patternType="solid"><fgColor rgb="FFE2E8F0"/></patternFill></fill>'       // 4: sección
            . '<fill><patternFill patternType="solid"><fgColor rgb="FF4338CA"/></patternFill></fill>'       // 5: th tabla
            . '<fill><patternFill patternType="solid"><fgColor rgb="FFF8FAFC"/></patternFill></fill>'       // 6: zebra
            . '<fill><patternFill patternType="solid"><fgColor rgb="FFFEE2E2"/></patternFill></fill>'       // 7: rojo
            . '<fill><patternFill patternType="solid"><fgColor rgb="FFFEF3C7"/></patternFill></fill>'       // 8: ámbar
            . '<fill><patternFill patternType="solid"><fgColor rgb="FFDCFCE7"/></patternFill></fill>'       // 9: verde
            . '</fills>'
            . '<borders count="2">'
            . '<border><left/><right/><top/><bottom/><diagonal/></border>'                                  // 0: sin borde
            . '<border>'                                                                                    // 1: borde fino
            . '<left style="thin"><color rgb="FFCBD5E1"/></left>'
            . '<right style="thin"><color rgb="FFCBD5E1"/></right>'
            . '<top style="thin"><color rgb="FFCBD5E1"/></top>'
            . '<bottom style="thin"><color rgb="FFCBD5E1"/></bottom>'
            . '<diagonal/>'
            . '</border>'
            . '</borders>'
            . '<cellStyleXfs count="1"><xf numFmtId="0" fontId="0" fillId="0" borderId="0"/></cellStyleXfs>'
            . '<cellXfs count="16">'
            . '<xf numFmtId="0" fontId="0" fillId="0" borderId="1" xfId="0" applyFont="1" applyBorder="1" applyAlignment="1"><alignment horizontal="left" vertical="center" wrapText="1"/></xf>'             // 0
            . '<xf numFmtId="0" fontId="1" fillId="2" borderId="0" xfId="0" applyFont="1" applyFill="1" applyAlignment="1"><alignment horizontal="left" vertical="center"/></xf>'                               // 1
            . '<xf numFmtId="0" fontId="2" fillId="3" borderId="1" xfId="0" applyFont="1" applyFill="1" applyBorder="1" applyAlignment="1"><alignment horizontal="left" vertical="center"/></xf>'                // 2
            . '<xf numFmtId="0" fontId="3" fillId="4" borderId="1" xfId="0" applyFont="1" applyFill="1" applyBorder="1" applyAlignment="1"><alignment horizontal="left" vertical="center"/></xf>'                // 3
            . '<xf numFmtId="0" fontId="4" fillId="5" borderId="1" xfId="0" applyFont="1" applyFill="1" applyBorder="1" applyAlignment="1"><alignment horizontal="center" vertical="center" wrapText="1"/></xf>' // 4
            . '<xf numFmtId="0" fontId="0" fillId="6" borderId="1" xfId="0" applyFont="1" applyFill="1" applyBorder="1" applyAlignment="1"><alignment horizontal="left" vertical="center" wrapText="1"/></xf>'   // 5
            . '<xf numFmtId="164" fontId="0" fillId="0" borderId="1" xfId="0" applyNumberFormat="1" applyFont="1" applyBorder="1" applyAlignment="1"><alignment horizontal="right" vertical="center"/></xf>'      // 6
            . '<xf numFmtId="164" fontId="0" fillId="6" borderId="1" xfId="0" applyNumberFormat="1" applyFont="1" applyFill="1" applyBorder="1" applyAlignment="1"><alignment horizontal="right" vertical="center"/></xf>' // 7
            . '<xf numFmtId="0" fontId="5" fillId="7" borderId="1" xfId="0" applyFont="1" applyFill="1" applyBorder="1" applyAlignment="1"><alignment horizontal="center" vertical="center" wrapText="1"/></xf>' // 8
            . '<xf numFmtId="0" fontId="3" fillId="8" borderId="1" xfId="0" applyFont="1" applyFill="1" applyBorder="1" applyAlignment="1"><alignment horizontal="center" vertical="center" wrapText="1"/></xf>' // 9
            . '<xf numFmtId="0" fontId="6" fillId="9" borderId="1" xfId="0" applyFont="1" applyFill="1" applyBorder="1" applyAlignment="1"><alignment horizontal="center" vertical="center" wrapText="1"/></xf>' // 10
            . '<xf numFmtId="1" fontId="0" fillId="0" borderId="1" xfId="0" applyNumberFormat="1" applyFont="1" applyBorder="1" applyAlignment="1"><alignment horizontal="center" vertical="center"/></xf>'     // 11
            . '<xf numFmtId="1" fontId="0" fillId="6" borderId="1" xfId="0" applyNumberFormat="1" applyFont="1" applyFill="1" applyBorder="1" applyAlignment="1"><alignment horizontal="center" vertical="center"/></xf>' // 12
            . '<xf numFmtId="0" fontId="0" fillId="0" borderId="1" xfId="0" applyFont="1" applyBorder="1" applyAlignment="1"><alignment horizontal="center" vertical="center" wrapText="1"/></xf>'            // 13
            . '<xf numFmtId="0" fontId="0" fillId="6" borderId="1" xfId="0" applyFont="1" applyFill="1" applyBorder="1" applyAlignment="1"><alignment horizontal="center" vertical="center" wrapText="1"/></xf>' // 14
            . '<xf numFmtId="0" fontId="3" fillId="0" borderId="1" xfId="0" applyFont="1" applyBorder="1" applyAlignment="1"><alignment horizontal="left" vertical="center" wrapText="1"/></xf>'               // 15
            . '</cellXfs>'
            . '<cellStyles count="1"><cellStyle name="Normal" xfId="0" builtinId="0"/></cellStyles>'
            . '</styleSheet>';
    }
}

if (!function_exists('gedeconXlsxCellXml')) {
    /**
     * Renderiza una celda XML.
     * $celda puede ser un escalar o un array ['v' => valor, 't' => 'str'|'int'|'dec'|'center'|'badge_ok'|'badge_warn'|'badge_risk'|'kpi_label'|'kpi_val', 's' => int]
     */
    function gedeconXlsxCellXml(string $ref, $celda, bool $esZebra = false, ?int $estiloForzado = null): array
    {
        $tipo = 'auto';
        $val = $celda;
        $estilo = $estiloForzado;

        if (is_array($celda)) {
            $val = $celda['v'] ?? '';
            $tipo = (string)($celda['t'] ?? 'auto');
            if (isset($celda['s'])) {
                $estilo = (int)$celda['s'];
            }
        }

        if ($tipo === 'auto') {
            if (is_int($val)) {
                $tipo = 'int';
            } elseif (is_float($val)) {
                $tipo = 'dec';
            } else {
                $tipo = 'str';
            }
        }

        if ($estilo === null) {
            switch ($tipo) {
                case 'int':
                    $estilo = $esZebra ? 12 : 11;
                    break;
                case 'dec':
                    $estilo = $esZebra ? 7 : 6;
                    break;
                case 'center':
                    $estilo = $esZebra ? 14 : 13;
                    break;
                case 'badge_risk':
                    $estilo = 8;
                    break;
                case 'badge_warn':
                    $estilo = 9;
                    break;
                case 'badge_ok':
                    $estilo = 10;
                    break;
                case 'kpi_label':
                    $estilo = 3;
                    break;
                case 'kpi_val':
                    $estilo = 15;
                    break;
                default:
                    $estilo = $esZebra ? 5 : 0;
                    break;
            }
        }

        if (($tipo === 'int' || $tipo === 'dec') && is_numeric($val)) {
            $numStr = ($tipo === 'int') ? (string)(int)$val : number_format((float)$val, 2, '.', '');
            $xml = '<c r="' . $ref . '" s="' . $estilo . '"><v>' . $numStr . '</v></c>';
            return [$xml, strlen($numStr)];
        }

        $txt = (string)($val ?? '');
        $xml = '<c r="' . $ref . '" t="inlineStr" s="' . $estilo . '"><is><t xml:space="preserve">' . gedeconXlsxEsc($txt) . '</t></is></c>';
        return [$xml, mb_strlen($txt, 'UTF-8')];
    }
}

if (!function_exists('gedeconXlsxSheetXml')) {
    /**
     * Genera el XML de una hoja con título, subtítulo, tablas o bloques de resumen.
     * Estructura de $hoja:
     *   - name: string
     *   - title: string (opcional)
     *   - subtitle: string (opcional)
     *   - headers: array<int, string> (para hojas tabulares)
     *   - rows: array<int, array> (filas de datos)
     *   - blocks: array<int, array{section?: string, headers?: array, rows: array}> (para hojas con varias secciones limpias)
     *   - empty_message: string (opcional)
     */
    function gedeconXlsxSheetXml(array $hoja): string
    {
        $maxCols = 1;
        if (!empty($hoja['headers'])) {
            $maxCols = max($maxCols, count($hoja['headers']));
        }
        if (!empty($hoja['rows'])) {
            foreach ($hoja['rows'] as $r) {
                $maxCols = max($maxCols, count($r));
            }
        }
        if (!empty($hoja['blocks'])) {
            foreach ($hoja['blocks'] as $b) {
                if (!empty($b['headers'])) {
                    $maxCols = max($maxCols, count($b['headers']));
                }
                foreach (($b['rows'] ?? []) as $r) {
                    $maxCols = max($maxCols, count($r));
                }
            }
        }
        $maxCols = max(2, $maxCols);

        $colWidths = array_fill(1, $maxCols, 12);
        $rowsXml = '';
        $merges = [];
        $autoFilter = '';
        $freezeRow = 0;
        $rowNum = 1;

        $addMergedBanner = static function (string $texto, int $estilo, float $altura) use (&$rowsXml, &$merges, &$rowNum, $maxCols): void {
            $lastCol = gedeconXlsxCol($maxCols);
            $rowsXml .= '<row r="' . $rowNum . '" ht="' . $altura . '" customHeight="1">';
            $rowsXml .= '<c r="A' . $rowNum . '" t="inlineStr" s="' . $estilo . '"><is><t xml:space="preserve">' . gedeconXlsxEsc($texto) . '</t></is></c>';
            for ($c = 2; $c <= $maxCols; $c++) {
                $rowsXml .= '<c r="' . gedeconXlsxCol($c) . $rowNum . '" s="' . $estilo . '"/>';
            }
            $rowsXml .= '</row>';
            if ($maxCols > 1) {
                $merges[] = 'A' . $rowNum . ':' . $lastCol . $rowNum;
            }
            $rowNum++;
        };

        if (!empty($hoja['title'])) {
            $addMergedBanner((string)$hoja['title'], 1, 28);
        }
        if (!empty($hoja['subtitle'])) {
            $addMergedBanner((string)$hoja['subtitle'], 2, 20);
        }
        if ($rowNum > 1) {
            // Fila separadora liviana
            $rowsXml .= '<row r="' . $rowNum . '" ht="8" customHeight="1"/>';
            $rowNum++;
        }

        // Modo 1: Hoja tabular principal (con encabezado congelado y autofiltro)
        if (!empty($hoja['headers'])) {
            $headerRowNum = $rowNum;
            $freezeRow = $headerRowNum;
            $rowsXml .= '<row r="' . $rowNum . '" ht="24" customHeight="1">';
            foreach (array_values($hoja['headers']) as $idx => $hTxt) {
                $cIdx = $idx + 1;
                $ref = gedeconXlsxCol($cIdx) . $rowNum;
                [$cellXml, $len] = gedeconXlsxCellXml($ref, (string)$hTxt, false, 4);
                $rowsXml .= $cellXml;
                $colWidths[$cIdx] = max($colWidths[$cIdx] ?? 12, min(46, $len + 5));
            }
            $rowsXml .= '</row>';
            $rowNum++;

            $datos = $hoja['rows'] ?? [];
            if (count($datos) === 0) {
                $msg = (string)($hoja['empty_message'] ?? 'Sin registros para el período seleccionado.');
                $addMergedBanner($msg, 2, 22);
            } else {
                foreach ($datos as $rIdx => $fila) {
                    $esZebra = ($rIdx % 2 === 1);
                    $rowsXml .= '<row r="' . $rowNum . '" ht="20" customHeight="1">';
                    foreach (array_values($fila) as $idx => $celda) {
                        $cIdx = $idx + 1;
                        $ref = gedeconXlsxCol($cIdx) . $rowNum;
                        [$cellXml, $len] = gedeconXlsxCellXml($ref, $celda, $esZebra);
                        $rowsXml .= $cellXml;
                        $colWidths[$cIdx] = max($colWidths[$cIdx] ?? 12, min(46, $len + 4));
                    }
                    $rowsXml .= '</row>';
                    $rowNum++;
                }
                $lastDataRow = $rowNum - 1;
                $autoFilter = 'A' . $headerRowNum . ':' . gedeconXlsxCol(count($hoja['headers'])) . $lastDataRow;
            }
        }

        // Modo 2: Hoja compuesta por bloques ordenados (ej. Resumen o Alertas y Retiros)
        if (!empty($hoja['blocks'])) {
            foreach ($hoja['blocks'] as $bIdx => $bloque) {
                if ($bIdx > 0) {
                    $rowsXml .= '<row r="' . $rowNum . '" ht="10" customHeight="1"/>';
                    $rowNum++;
                }
                if (!empty($bloque['section'])) {
                    $addMergedBanner((string)$bloque['section'], 3, 22);
                }
                if (!empty($bloque['headers'])) {
                    $rowsXml .= '<row r="' . $rowNum . '" ht="23" customHeight="1">';
                    foreach (array_values($bloque['headers']) as $idx => $hTxt) {
                        $cIdx = $idx + 1;
                        $ref = gedeconXlsxCol($cIdx) . $rowNum;
                        [$cellXml, $len] = gedeconXlsxCellXml($ref, (string)$hTxt, false, 4);
                        $rowsXml .= $cellXml;
                        $colWidths[$cIdx] = max($colWidths[$cIdx] ?? 12, min(46, $len + 5));
                    }
                    $rowsXml .= '</row>';
                    $rowNum++;
                }
                $bRows = $bloque['rows'] ?? [];
                if (count($bRows) === 0) {
                    $addMergedBanner((string)($bloque['empty_message'] ?? 'Sin registros en esta sección.'), 2, 20);
                } else {
                    foreach ($bRows as $rIdx => $fila) {
                        $esZebra = (!empty($bloque['headers']) && ($rIdx % 2 === 1));
                        $rowsXml .= '<row r="' . $rowNum . '" ht="20" customHeight="1">';
                        foreach (array_values($fila) as $idx => $celda) {
                            $cIdx = $idx + 1;
                            $ref = gedeconXlsxCol($cIdx) . $rowNum;
                            [$cellXml, $len] = gedeconXlsxCellXml($ref, $celda, $esZebra);
                            $rowsXml .= $cellXml;
                            $colWidths[$cIdx] = max($colWidths[$cIdx] ?? 12, min(48, $len + 4));
                        }
                        $rowsXml .= '</row>';
                        $rowNum++;
                    }
                }
            }
        }

        // Construir <sheetViews>
        $sheetViews = '<sheetViews><sheetView workbookViewId="0">';
        if ($freezeRow > 0) {
            $sheetViews .= '<pane ySplit="' . $freezeRow . '" topLeftCell="A' . ($freezeRow + 1) . '" activePane="bottomLeft" state="frozen"/>';
        }
        $sheetViews .= '</sheetView></sheetViews>';

        // Construir <cols>
        $colsXml = '<cols>';
        for ($c = 1; $c <= $maxCols; $c++) {
            $w = number_format((float)($colWidths[$c] ?? 14), 2, '.', '');
            $colsXml .= '<col min="' . $c . '" max="' . $c . '" width="' . $w . '" customWidth="1"/>';
        }
        $colsXml .= '</cols>';

        // Orden estricto ECMA-376: sheetViews -> sheetFormatPr -> cols -> sheetData -> autoFilter -> mergeCells -> pageMargins
        $xml = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>' . "\n"
            . '<worksheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main">'
            . $sheetViews
            . '<sheetFormatPr defaultRowHeight="20"/>'
            . $colsXml
            . '<sheetData>' . $rowsXml . '</sheetData>';

        if ($autoFilter !== '') {
            $xml .= '<autoFilter ref="' . $autoFilter . '"/>';
        }
        if (count($merges) > 0) {
            $xml .= '<mergeCells count="' . count($merges) . '">';
            foreach ($merges as $mRef) {
                $xml .= '<mergeCell ref="' . $mRef . '"/>';
            }
            $xml .= '</mergeCells>';
        }

        $xml .= '<pageMargins left="0.5" right="0.5" top="0.6" bottom="0.6" header="0.3" footer="0.3"/>'
            . '</worksheet>';

        return $xml;
    }
}

if (!function_exists('gedeconGenerarXlsxBinario')) {
    /**
     * Genera el contenido binario de un libro Excel .xlsx con una o más hojas.
     * @param array<int, array> $hojas
     */
    function gedeconGenerarXlsxBinario(array $hojas): string
    {
        if (count($hojas) === 0) {
            $hojas = [['name' => 'Reporte', 'headers' => ['Detalle'], 'rows' => []]];
        }

        $archivos = [];
        $contentTypesSheets = '';
        $workbookSheets = '';
        $workbookRels = '';
        $usados = [];

        foreach (array_values($hojas) as $idx => $hoja) {
            $num = $idx + 1;
            $rawName = (string)($hoja['name'] ?? ('Hoja ' . $num));
            $cleanName = preg_replace('/[\\\\\/\?\*\[\]\:]/', '', $rawName) ?? ('Hoja ' . $num);
            $cleanName = trim(mb_substr($cleanName, 0, 31, 'UTF-8'));
            if ($cleanName === '') {
                $cleanName = 'Hoja ' . $num;
            }
            $baseName = $cleanName;
            $suf = 2;
            while (isset($usados[mb_strtolower($cleanName, 'UTF-8')])) {
                $cleanName = mb_substr($baseName, 0, 28, 'UTF-8') . ' ' . $suf;
                $suf++;
            }
            $usados[mb_strtolower($cleanName, 'UTF-8')] = true;

            $archivos["xl/worksheets/sheet{$num}.xml"] = gedeconXlsxSheetXml($hoja);
            $contentTypesSheets .= '<Override PartName="/xl/worksheets/sheet' . $num . '.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.worksheet+xml"/>';
            $workbookSheets .= '<sheet name="' . gedeconXlsxEsc($cleanName) . '" sheetId="' . $num . '" r:id="rId' . $num . '"/>';
            $workbookRels .= '<Relationship Id="rId' . $num . '" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/worksheet" Target="worksheets/sheet' . $num . '.xml"/>';
        }

        $styleRid = count($hojas) + 1;
        $workbookRels .= '<Relationship Id="rId' . $styleRid . '" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/styles" Target="styles.xml"/>';

        $archivos['[Content_Types].xml'] = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>' . "\n"
            . '<Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types">'
            . '<Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/>'
            . '<Default Extension="xml" ContentType="application/xml"/>'
            . '<Override PartName="/xl/workbook.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.sheet.main+xml"/>'
            . '<Override PartName="/xl/styles.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.styles+xml"/>'
            . $contentTypesSheets
            . '</Types>';

        $archivos['_rels/.rels'] = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>' . "\n"
            . '<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'
            . '<Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/officeDocument" Target="xl/workbook.xml"/>'
            . '</Relationships>';

        $archivos['xl/workbook.xml'] = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>' . "\n"
            . '<workbook xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main" xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships">'
            . '<sheets>' . $workbookSheets . '</sheets>'
            . '</workbook>';

        $archivos['xl/_rels/workbook.xml.rels'] = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>' . "\n"
            . '<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'
            . $workbookRels
            . '</Relationships>';

        $archivos['xl/styles.xml'] = gedeconXlsxStylesXml();

        return gedeconCrearZipBinario($archivos);
    }
}

if (!function_exists('gedeconDescargarXlsx')) {
    /**
     * Envía las cabeceras HTTP y descarga un libro .xlsx limpio.
     */
    function gedeconDescargarXlsx(string $nombreArchivo, array $hojas): void
    {
        $fname = preg_replace('/[^a-zA-Z0-9._-]/', '_', $nombreArchivo) ?: 'reporte_gedecon.xlsx';
        if (strtolower(substr($fname, -5)) !== '.xlsx') {
            $fname .= '.xlsx';
        }
        $bin = gedeconGenerarXlsxBinario($hojas);

        if (ob_get_level() > 0) {
            @ob_end_clean();
        }
        header('Content-Type: application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');
        header('Content-Disposition: attachment; filename="' . $fname . '"');
        header('Content-Length: ' . strlen($bin));
        header('Cache-Control: max-age=0');
        echo $bin;
        exit;
    }
}
