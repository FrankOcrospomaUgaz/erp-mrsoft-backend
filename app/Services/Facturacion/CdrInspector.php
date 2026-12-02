<?php

namespace App\Services\Facturacion;

use ZipArchive;

class CdrInspector
{
    public static function contieneAceptacion(string $zipBinary, string $serie, int $correlativo): bool
    {
        // HotelHUB toma el XML de respuesta SUNAT como la entrada R-*.xml del ZIP.
        return self::extraerCdr($zipBinary) !== null;
    }

    public static function contieneCdr(string $zipBinary, string $serie, int $correlativo): bool
    {
        return self::extraerCdr($zipBinary) !== null;
    }

    public static function extraerCdr(string $zipBinary): ?array
    {
        return self::extraerXmlDeZip($zipBinary, true);
    }

    public static function extraerXmlEmitido(string $zipBinary): ?array
    {
        return self::extraerXmlDeZip($zipBinary, false);
    }

    private static function extraerXmlDeZip(string $zipBinary, bool $esCdr): ?array
    {
        if (!class_exists(ZipArchive::class)) {
            return null;
        }

        $temporary = tmpfile();
        if ($temporary === false) {
            return null;
        }

        $metadata = stream_get_meta_data($temporary);
        fwrite($temporary, $zipBinary);
        fflush($temporary);

        $zip = new ZipArchive();
        if ($zip->open($metadata['uri']) !== true) {
            fclose($temporary);
            return null;
        }

        try {
            for ($index = 0; $index < $zip->numFiles; $index++) {
                $entry = $zip->getNameIndex($index);
                if (!is_string($entry)
                    || strtolower(pathinfo($entry, PATHINFO_EXTENSION)) !== 'xml'
                    || (stripos(basename($entry), 'R-') === 0) !== $esCdr) {
                    continue;
                }

                $content = $zip->getFromIndex($index);
                if (is_string($content)) {
                    return ['content' => $content, 'filename' => basename($entry)];
                }
            }
        } finally {
            $zip->close();
            fclose($temporary);
        }

        return null;
    }
}
