<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class ComprobanteResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'cliente_id' => $this->cliente_id,
            'receptor_documento' => $this->receptor_documento,
            'receptor_nombre' => $this->receptor_nombre,
            'receptor_direccion' => $this->receptor_direccion,
            'cliente' => $this->whenLoaded('cliente', fn () => new ClienteResource($this->cliente)),
            'contrato_id' => $this->contrato_id,
            'cuota_id' => $this->cuota_id,
            'cuenta_por_cobrar' => $this->whenLoaded('cuota', function () {
                if (!$this->cuota) {
                    return null;
                }

                $cuota = $this->cuota;
                $montoPagado = $cuota->relationLoaded('pagos_cuota')
                    ? $cuota->pagos_cuota->where('estado_revision', 'aprobado')->sum('monto_pagado')
                    : $cuota->pagos_cuota()->where('estado_revision', 'aprobado')->sum('monto_pagado');

                return [
                    'id' => $cuota->id,
                    'contrato_id' => $cuota->contrato_id,
                    'contrato_numero' => $cuota->contrato?->numero,
                    'cliente' => $cuota->contrato?->cliente?->razon_social
                        ?? $cuota->contrato?->cliente?->nombre_comercial,
                    'monto_total' => (float) $cuota->monto,
                    'monto_pagado' => round((float) $montoPagado, 2),
                    'monto_pendiente' => round(max(0, (float) $cuota->monto - (float) $montoPagado), 2),
                    'fecha_vencimiento' => $cuota->fecha_vencimiento?->format('Y-m-d'),
                    'fecha_pago' => $cuota->fecha_pago?->format('Y-m-d'),
                    'situacion' => $cuota->situacion,
                ];
            }),
            'comprobante_origen_id' => $this->comprobante_origen_id,
            'reemplazado' => $this->whenLoaded('reemplazo', fn () => $this->reemplazo !== null),
            'facturador_id' => $this->facturador_id,
            'tipo_documento' => $this->tipo_documento,
            'serie' => $this->serie,
            'correlativo' => str_pad((string) $this->correlativo, 8, '0', STR_PAD_LEFT),
            'numero' => $this->serie . '-' . str_pad((string) $this->correlativo, 8, '0', STR_PAD_LEFT),
            'moneda' => $this->moneda,
            'forma_pago' => $this->forma_pago,
            'fecha_emision' => optional($this->fecha_emision)->format('Y-m-d'),
            'hora_emision' => $this->hora_emision,
            'subtotal' => $this->subtotal,
            'igv' => $this->igv,
            'total' => $this->total,
            'estado' => $this->estado,
            'estado_label' => $this->estadoLabel(),
            'solicitud_facturador_id' => $this->solicitud_facturador_id,
            'nombre_documento' => $this->nombre_documento,
            'xml_path' => $this->xml_path,
            'cdr_path' => $this->cdr_path,
            'zip_path' => $this->zip_path,
            'pdf_path' => $this->pdf_path,
            'sunat_response' => $this->when($request->routeIs('comprobantes.show'), $this->sunat_response),
            'sunat_request' => $this->when($request->routeIs('comprobantes.show'), $this->sunat_request),
            'tiene_cdr_aceptado' => $this->tieneCdrAceptado(),
            'error_code' => $this->estadoAceptado() ? null : $this->error_code,
            'error_text' => $this->estadoAceptado() ? null : $this->error_text,
            'mensaje_facturador' => $this->estadoAceptado()
                ? (data_get($this->sunat_response, 'sync_facturador.error_text')
                    ?? data_get($this->sunat_response, 'sync_facturador.mensaje')
                    ?? data_get($this->sunat_response, 'sync_facturador.message'))
                : null,
            'facturador_modo' => $this->whenLoaded('facturador', fn () => $this->facturador?->modo),
            'facturador_configurado' => $this->whenLoaded('facturador', fn () => $this->facturador
                && filled($this->facturador->empresa_id)
                && filled($this->facturador->usuario_sol)
                && filled($this->facturador->clave_sol)
                && filled($this->tipo_documento === 'B' ? $this->facturador->wsdl_boleta : $this->facturador->wsdl_factura)),
            'fecha_envio' => $this->fecha_envio,
            'fecha_respuesta' => $this->fecha_respuesta,
            'estado_envio_cliente' => $this->estado_envio_cliente ?? 'pendiente',
            'estado_envio_cliente_label' => $this->estadoEnvioClienteLabel(),
            'fecha_envio_cliente' => $this->fecha_envio_cliente,
            'celular_envio_cliente' => $this->celular_envio_cliente,
            'error_envio_cliente' => $this->error_envio_cliente,
            'detalles' => ComprobanteDetalleResource::collection($this->whenLoaded('detalles')),
            'created_at' => $this->created_at,
        ];
    }

    private function estadoLabel(): string
    {
        return match ($this->estado) {
            'E' => 'Pendiente',
            'R' => 'Enviado',
            'M', 'T' => 'Aceptado',
            'I', 'V' => 'Rechazado',
            'U' => 'Baja aceptada',
            'X' => 'Error',
            default => 'Desconocido',
        };
    }

    private function estadoAceptado(): bool
    {
        return in_array($this->estado, ['M', 'T', 'U'], true);
    }

    private function estadoEnvioClienteLabel(): string
    {
        return match ($this->estado_envio_cliente) {
            'enviado' => 'Notificado por WhatsApp',
            'error' => 'Fallo en notificación',
            default => 'Pendiente de notificación',
        };
    }
}
