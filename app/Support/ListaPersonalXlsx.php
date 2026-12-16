<?php

namespace App\Support;

use RuntimeException;
use SimpleXMLElement;
use ZipArchive;

final class ListaPersonalXlsx
{
    public function leer(string $ruta): array
    {
        if (!class_exists(ZipArchive::class) || !function_exists('simplexml_load_string')) {
            throw new RuntimeException('PHP necesita las extensiones ZIP y SimpleXML para leer el Excel.');
        }
        if (filesize($ruta) === false || filesize($ruta) > 5_000_000) {
            throw new RuntimeException('El Excel no debe superar 5 MB.');
        }
        $zip = new ZipArchive();
        if ($zip->open($ruta, ZipArchive::RDONLY) !== true) {
            throw new RuntimeException('No se pudo abrir el archivo XLSX.');
        }

        try {
            $libro = $this->xml($zip, 'xl/workbook.xml');
            $hojas = $libro->sheets->sheet;
            if (count($hojas) !== 1) {
                throw new RuntimeException('Usa un Excel con una sola hoja de personal.');
            }
            $id = (string) $hojas[0]->attributes('http://schemas.openxmlformats.org/officeDocument/2006/relationships')->id;
            $relaciones = $this->xml($zip, 'xl/_rels/workbook.xml.rels');
            $destino = '';
            foreach ($relaciones->Relationship as $relacion) {
                if ((string) $relacion['Id'] === $id && (string) $relacion['TargetMode'] !== 'External') {
                    $destino = (string) $relacion['Target'];
                    break;
                }
            }
            $destino = str_starts_with($destino, '/') ? ltrim($destino, '/') : 'xl/'.$destino;
            if (!preg_match('~\Axl/worksheets/[A-Za-z0-9_-]+\.xml\z~', $destino)) {
                throw new RuntimeException('La hoja del libro no es válida.');
            }
            $compartidas = [];
            if ($zip->locateName('xl/sharedStrings.xml') !== false) {
                foreach ($this->xml($zip, 'xl/sharedStrings.xml')->si as $cadena) {
                    $compartidas[] = $this->texto($cadena);
                }
            }

            return $this->filas($this->xml($zip, $destino), $compartidas);
        } finally {
            $zip->close();
        }
    }

    private function xml(ZipArchive $zip, string $nombre): SimpleXMLElement
    {
        $info = $zip->statName($nombre);
        if (!$info || $info['size'] > 5_000_000) {
            throw new RuntimeException('El XLSX tiene un componente faltante o demasiado grande.');
        }
        $datos = $zip->getFromName($nombre, $info['size']);
        if (!is_string($datos) || preg_match('/<!DOCTYPE|<!ENTITY/i', str_replace("\0", '', $datos))) {
            throw new RuntimeException('El XLSX contiene XML no admitido.');
        }
        $xml = @simplexml_load_string($datos, SimpleXMLElement::class, LIBXML_NONET);
        if (!$xml) {
            throw new RuntimeException('El XLSX contiene XML inválido.');
        }

        return $xml;
    }

    private function texto(SimpleXMLElement $el): string
    {
        if (isset($el->t)) {
            return (string) $el->t;
        }
        $texto = '';
        foreach ($el->r as $fragmento) {
            $texto .= (string) $fragmento->t;
        }

        return $texto;
    }

    private function filas(SimpleXMLElement $hoja, array $compartidas): array
    {
        $encabezados = null;
        $personas = [];
        $filasAntesDeEncabezado = 0;
        foreach ($hoja->sheetData->row as $renglon) {
            $numero = (int) $renglon['r'];
            $columnas = [];
            foreach ($renglon->c as $celda) {
                if (!preg_match('/\A([A-Z]+)\d+\z/', (string) $celda['r'], $m)) {
                    continue;
                }
                if ($encabezados !== null && !in_array($m[1], $encabezados, true)) {
                    continue;
                }
                if (isset($celda->f)) {
                    throw new RuntimeException("Fila {$numero}: usa valores, no fórmulas, en el padrón.");
                }
                $columnas[$m[1]] = trim(match ((string) $celda['t']) {
                    's' => $compartidas[(int) (string) $celda->v] ?? '',
                    'inlineStr' => $this->texto($celda->is),
                    default => (string) $celda->v,
                });
            }
            if (!array_filter($columnas, fn ($v) => $v !== '')) {
                continue;
            }
            if ($encabezados === null) {
                $alias = [
                    'personal' => ['personal', 'nombre'],
                    'puesto' => ['puesto'],
                    'correo' => ['correo', 'e-mail', 'email', 'correo electrónico'],
                ];
                $encontrados = [];
                foreach ($alias as $campo => $equivalentes) {
                    $coincidencias = array_keys(array_filter($columnas, fn ($v) => in_array(mb_strtolower(ltrim($v, "\xEF\xBB\xBF")), $equivalentes, true)));
                    if (count($coincidencias) > 1) {
                        throw new RuntimeException("Fila {$numero}: columna {$campo} repetida.");
                    }
                    if ($coincidencias) {
                        $encontrados[$campo] = $coincidencias[0];
                    }
                }
                if (count($encontrados) === 3) {
                    $encabezados = $encontrados;
                } elseif (++$filasAntesDeEncabezado >= 5) {
                    throw new RuntimeException('No se encontraron los encabezados Nombre o Personal, Puesto y Correo.');
                }
                continue;
            }
            if (count($personas) >= 500) {
                throw new RuntimeException('El lote admite hasta 500 filas.');
            }
            $personas[] = [
                'fila' => $numero,
                'nombre' => $columnas[$encabezados['personal']] ?? '',
                'puesto' => mb_strtolower($columnas[$encabezados['puesto']] ?? ''),
                'email' => mb_strtolower($columnas[$encabezados['correo']] ?? ''),
            ];
        }
        if ($encabezados === null) {
            throw new RuntimeException('No se encontraron los encabezados Nombre o Personal, Puesto y Correo.');
        }
        if (!$personas) {
            throw new RuntimeException('El Excel no contiene filas de personal.');
        }

        return $personas;
    }
}
