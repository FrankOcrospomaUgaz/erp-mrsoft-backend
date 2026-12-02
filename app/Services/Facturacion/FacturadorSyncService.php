<?php

namespace App\Services\Facturacion;

use App\Models\Comprobante;
use App\Models\Facturador;
use Carbon\Carbon;
use Illuminate\Support\Facades\Storage;

class FacturadorSyncService
{
    public function __construct(private readonly SunatClient $sunatClient)
    {
    }

    public function sincronizar(string $fechaInicio, string $fechaFin): array
    {
        $resumen = ['consultados' => 0, 'actualizados' => 0, 'cdr_descargados' => 0, 'estados' => [], 'sin_coincidencia' => [], 'errores' => []];
        // Cada comprobante se debe consultar con las credenciales del facturador
        // que lo emitió. Consultar únicamente el emisor activo deja fuera estados
        // y CDR de comprobantes emitidos con configuraciones anteriores.
        $facturadores = Facturador::query()
            ->whereHas('comprobantes')
            ->get();

        foreach ($facturadores as $facturador) {
            $respuesta = $this->sunatClient->descargarComprobantes($facturador, $fechaInicio, $fechaFin);
            if (!($respuesta['ok'] ?? false)) {
                $resumen['errores'][] = [
                    'facturador' => $facturador->nombre_comercial ?: $facturador->razon_social,
                    'mensaje' => $respuesta['mensaje'] ?? 'No se pudo consultar el facturador.',
                ];
                continue;
            }

            $items = $respuesta['comprobantes'] ?? [];
            if (is_string($items)) {
                $items = json_decode($items, true) ?: [];
            }
            if (is_object($items)) {
                $items = (array) $items;
            }
            if (!is_array($items)) {
                continue;
            }

            $locales = Comprobante::with('detalles')
                ->where('facturador_id', $facturador->id)
                // Las fechas de consulta son fechas de envío del facturador y no
                // necesariamente coinciden con la fecha de emisión local.
                ->where(function ($query) use ($fechaInicio, $fechaFin) {
                    $query->whereBetween('fecha_emision', [$fechaInicio, $fechaFin])
                        ->orWhereBetween('fecha_envio', [Carbon::parse($fechaInicio)->startOfDay(), Carbon::parse($fechaFin)->endOfDay()])
                        ->orWhereIn('estado', ['E', 'R']);
                })
                ->get();

            foreach ($items as $item) {
                $item = is_object($item) ? (array) $item : $item;
                if (!is_array($item)) {
                    continue;
                }
                $resumen['consultados']++;
                $comprobante = $this->buscarComprobante($locales, $item);
                if (!$comprobante) {
                    $resumen['sin_coincidencia'][] = [
                        'facturador' => $facturador->nombre_comercial ?: $facturador->razon_social,
                        'id_solicitud' => $item['id_solicitud'] ?? null,
                        'nombre_solicitud' => $item['nombre_solicitud'] ?? null,
                        'tipo_documento' => $item['tipo_documento'] ?? null,
                    ];
                    continue;
                }

                $estadoProveedor = strtoupper((string) ($item['estado_solicitud'] ?? $item['estado'] ?? ''));
                $estadoLocal = $this->mapearEstado($estadoProveedor, $comprobante->tipo_documento);
                if (!$estadoLocal) {
                    $resumen['errores'][] = [
                        'facturador' => $facturador->nombre_comercial ?: $facturador->razon_social,
                        'mensaje' => 'Estado de facturador no reconocido: ' . ($estadoProveedor ?: '(vacío)'),
                        'comprobante' => $comprobante->serie . '-' . str_pad((string) $comprobante->correlativo, 8, '0', STR_PAD_LEFT),
                    ];
                    continue;
                }

                $idSolicitud = $item['id_solicitud'] ?? $comprobante->solicitud_facturador_id;
                $fechaEnvio = $this->parsearFecha($item['fechahora_enviosunat'] ?? null);
                $fechaRespuesta = $this->parsearFecha($item['fechahora_respuestasunat'] ?? null);
                $esAceptado = in_array($estadoLocal, ['M', 'T', 'U'], true);
                $actualizacion = [
                    'estado' => $estadoLocal,
                    'solicitud_facturador_id' => $idSolicitud ? (string) $idSolicitud : null,
                    'nombre_documento' => $item['nombre_solicitud'] ?? $comprobante->nombre_documento,
                    'fecha_envio' => $fechaEnvio ?? $comprobante->fecha_envio,
                    'fecha_respuesta' => $fechaRespuesta ?? $comprobante->fecha_respuesta,
                    'error_code' => $esAceptado ? null : ($item['error_code'] ?? null),
                    'error_text' => $esAceptado ? null : ($item['error_text'] ?? null),
                    'sunat_response' => array_merge($comprobante->sunat_response ?? [], [
                        'sync_facturador' => $item,
                        'estado_solicitud' => $estadoProveedor,
                        'sincronizado_en' => now()->toIso8601String(),
                    ]),
                ];

                if (in_array($estadoProveedor, ['C', 'I'], true) && $idSolicitud) {
                    $cdr = $this->sunatClient->descargarCdr($facturador, (string) $idSolicitud);
                    $zipBase64 = $cdr['file_base64'] ?? null;
                    $zipBinary = is_string($zipBase64) ? base64_decode($zipBase64, true) : false;
                    if (($cdr['ok'] ?? false) && is_string($zipBinary)
                        && CdrInspector::contieneCdr($zipBinary, (string) $comprobante->serie, (int) $comprobante->correlativo)) {
                        $path = sprintf(
                            'facturacion/%s-%08d/sunat.zip',
                            $comprobante->serie,
                            $comprobante->correlativo
                        );
                        Storage::disk('local')->put($path, $zipBinary);
                        $actualizacion['zip_path'] = $path;
                        $actualizacion['sunat_response'] = array_merge($actualizacion['sunat_response'], [
                            'fileZIPBASE64' => $zipBase64,
                            'sync_facturador' => array_merge($actualizacion['sunat_response']['sync_facturador'] ?? [], [
                                'estado_solicitud' => $estadoProveedor,
                                'sincronizado_en' => now()->toIso8601String(),
                            ]),
                        ]);
                        $resumen['cdr_descargados']++;
                    }
                }

                $comprobante->update($actualizacion);
                $resumen['actualizados']++;
                $resumen['estados'][$estadoLocal] = ($resumen['estados'][$estadoLocal] ?? 0) + 1;
            }
        }

        return $resumen;
    }

    private function buscarComprobante($locales, array $item): ?Comprobante
    {
        $idSolicitud = (string) ($item['id_solicitud'] ?? '');
        if ($idSolicitud !== '') {
            $match = $locales->first(fn ($local) => (string) $local->solicitud_facturador_id === $idSolicitud);
            if ($match) {
                return $match;
            }
        }

        $data = $item['data_solicitud'] ?? null;
        if (is_string($data)) {
            $data = json_decode($data, true) ?: [];
        }
        if (is_object($data)) {
            $data = (array) $data;
        }
        $data = is_array($data) ? $data : [];
        $referencia = (string) ($item['nombre_solicitud'] ?? $data['numero'] ?? $data['numeracion'] ?? '');
        $documento = $data['comprobante'] ?? null;
        if (is_string($documento)) {
            $documento = json_decode($documento, true) ?: [];
        }
        if (is_object($documento)) {
            $documento = (array) $documento;
        }
        $documento = is_array($documento) ? $documento : [];

        $tipo = strtoupper((string) ($item['tipo_documento'] ?? ''));
        $referenciaDocumento = $documento['numerofactura'] ?? $documento['numeroboleta'] ?? $referencia;
        if (preg_match('/([A-Z0-9]{3,4})-(\d{1,8})/i', (string) $referenciaDocumento, $parts)) {
            $serie = strtoupper($parts[1]);
            $correlativo = (int) $parts[2];
            if (preg_match('/^\d{3}$/', $serie)) {
                $serie = ($tipo === 'B' || isset($data['serieboleta']) ? 'B' : 'F') . $serie;
            }
        } else {
            $serieRaw = (string) ($data['serie'] ?? $data['seriefactura'] ?? $data['serieboleta'] ?? '');
            $serie = strtoupper($serieRaw);
            if ($serie && preg_match('/^\d{3}$/', $serie)) {
                $serie = ($tipo === 'B' || isset($data['serieboleta']) ? 'B' : 'F') . $serie;
            }
            $correlativo = $data['correlativo'] ?? $data['numero_correlativo']
                ?? $data['correlativofactura'] ?? $data['correlativoboleta'] ?? null;
        }
        if (!$serie || $correlativo === null) {
            return null;
        }

        return $locales->first(fn ($local) => strtoupper($local->serie) === strtoupper($serie)
            && (int) $local->correlativo === (int) $correlativo
            && (!in_array($tipo, ['F', 'B'], true) || $tipo === $local->tipo_documento));
    }

    private function mapearEstado(string $estado, string $tipoDocumento): ?string
    {
        return match ($estado) {
            // Estados equivalentes a SolicitudController::sync de HotelHUB.
            'C' => $tipoDocumento === 'B' ? 'M' : 'T',
            'I' => $tipoDocumento === 'B' ? 'V' : 'I',
            'T' => 'T',
            'E' => 'R',
            'B' => 'R',
            default => null,
        };
    }

    private function parsearFecha(?string $fecha): ?Carbon
    {
        if (!$fecha) {
            return null;
        }

        try {
            return Carbon::parse($fecha);
        } catch (\Throwable) {
            return null;
        }
    }
}
