<?php

namespace App\Services\Facturacion;

use App\Models\Comprobante;
use App\Models\Facturador;
use Illuminate\Support\Str;
use JsonException;
use SoapClient;
use SoapFault;

class SunatClient
{
    public function descargarComprobantes(Facturador $facturador, string $fechaInicio, string $fechaFin): array
    {
        return $this->consultarFacturador($facturador, 'descargar', [
            'fechainicio' => $fechaInicio,
            'fechafinal' => $fechaFin,
        ]);
    }

    public function descargarCdr(Facturador $facturador, string $idSolicitud): array
    {
        return $this->consultarFacturador($facturador, 'descargarCDR', [
            'id_solicitud' => $idSolicitud,
        ]);
    }

    public function enviar(Comprobante $comprobante, Facturador $facturador, array $payload): array
    {
        if ($facturador->modo !== 'produccion') {
            return $this->simularRespuesta($comprobante);
        }

        if (!$facturador->empresa_id || !$facturador->usuario_sol || !$facturador->clave_sol) {
            return [
                'ok' => false,
                'code' => 'CONFIG',
                'mensaje' => 'Facturador en produccion sin ID de empresa o credenciales WSDL completas.',
            ];
        }

        $wsdl = $comprobante->tipo_documento === 'B'
            ? $facturador->wsdl_boleta
            : $facturador->wsdl_factura;

        if (!$wsdl) {
            return [
                'ok' => false,
                'code' => 'CONFIG_WSDL',
                'mensaje' => 'No se configuro la URL WSDL para este tipo de comprobante.',
            ];
        }

        try {
            $client = new SoapClient($this->wsdlUrl($wsdl), [
                'cache_wsdl' => WSDL_CACHE_NONE,
                'connection_timeout' => 30,
                'exceptions' => true,
                'trace' => true,
            ]);

            $operation = $comprobante->tipo_documento === 'B' ? 'enviarBoleta' : 'enviarFactura';
            [$usuarioWsdl, $claveWsdl] = $this->credencialesWsdl($facturador);

            // HotelHUB identifica los argumentos del WSDL por nombre: ruc, password y json.
            $raw = $client->__soapCall($operation, [
                'ruc' => $usuarioWsdl,
                'password' => $claveWsdl,
                // El servicio SOAP legado puede fallar al recibir UTF-8 literal;
                // JSON estándar escapa Unicode y conserva el texto al decodificarlo.
                'json' => json_encode($payload, JSON_THROW_ON_ERROR),
            ]);

            return $this->normalizarRespuesta($raw, [$usuarioWsdl, $claveWsdl]);
        } catch (SoapFault $e) {
            return [
                'ok' => false,
                'code' => 'SOAP',
                'mensaje' => 'Error SOAP con el servidor de facturación: ' . $e->getMessage(),
                'detalle_error' => $e->getMessage(),
            ];
        } catch (JsonException $e) {
            return [
                'ok' => false,
                'code' => 'JSON',
                'mensaje' => 'No se pudo preparar el comprobante: ' . $e->getMessage(),
                'detalle_error' => $e->getMessage(),
            ];
        } catch (\Throwable $e) {
            return [
                'ok' => false,
                'code' => 'CONEXION',
                'mensaje' => 'Error de conexión con el facturador: ' . $e->getMessage(),
                'detalle_error' => $e->getMessage(),
            ];
        }
    }

    private function wsdlUrl(string $url): string
    {
        return str_contains($url, '?') ? $url : $url . '?wsdl';
    }

    private function credencialesWsdl(Facturador $facturador): array
    {
        return [
            trim((string) ($facturador->usuario_sol ?: $facturador->ruc)),
            (string) ($facturador->clave_sol ?: $facturador->token),
        ];
    }

    private function consultarFacturador(Facturador $facturador, string $operacion, array $consulta): array
    {
        $wsdl = $facturador->wsdl_consulta ?: config('facturacion.wsdl.consulta');
        [$usuarioWsdl, $claveWsdl] = $this->credencialesWsdl($facturador);

        if ($facturador->modo !== 'produccion') {
            return ['ok' => false, 'code' => 'SIMULACION', 'mensaje' => 'La consulta al facturador requiere modo producción.'];
        }

        if (!$wsdl || !$usuarioWsdl || !$claveWsdl) {
            return ['ok' => false, 'code' => 'CONFIG', 'mensaje' => 'Falta configurar el WSDL de consulta o sus credenciales.'];
        }

        try {
            $client = new SoapClient($this->wsdlUrl((string) $wsdl), [
                'cache_wsdl' => WSDL_CACHE_NONE,
                'connection_timeout' => 30,
                'exceptions' => true,
                'trace' => true,
            ]);

            $raw = $client->__soapCall($operacion, [
                'ruc' => $usuarioWsdl,
                'password' => $claveWsdl,
                'json' => json_encode($consulta, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE),
            ]);

            return $this->normalizarRespuesta($raw, [$usuarioWsdl, $claveWsdl]);
        } catch (SoapFault $e) {
            return [
                'ok' => false,
                'code' => 'SOAP',
                'mensaje' => 'Error SOAP al consultar el facturador: ' . $e->getMessage(),
            ];
        } catch (\Throwable $e) {
            return [
                'ok' => false,
                'code' => 'CONSULTA',
                'mensaje' => 'No se pudo consultar el facturador: ' . $e->getMessage(),
            ];
        }
    }

    private function normalizarRespuesta(mixed $raw, array $secretos = []): array
    {
        if (is_object($raw) && property_exists($raw, 'return')) {
            $raw = $raw->return;
        }

        if (is_string($raw)) {
            $decoded = json_decode($raw, true);
            if (json_last_error() !== JSON_ERROR_NONE) {
                return [
                    'ok' => false,
                    'code' => 'RESPUESTA_INVALIDA',
                    'mensaje' => 'El facturador devolvio una respuesta no valida: ' . $this->redactarTexto($raw, $secretos),
                    'respuesta_original' => $this->redactarTexto($raw, $secretos),
                ];
            }
            $raw = $decoded;
        }

        if (!is_array($raw)) {
            return [
                'ok' => false,
                'code' => 'RESPUESTA_VACIA',
                'mensaje' => 'El facturador no devolvio una respuesta valida.',
                'respuesta_original' => $this->redactarValor($raw, $secretos),
            ];
        }

        $raw = $this->redactarValor($raw, $secretos);

        $code = $raw['code'] ?? $raw['codigo'] ?? $raw['cod_sunat'] ?? $raw['codsunat'] ?? null;
        $explicitSuccess = $raw['ok'] ?? $raw['success'] ?? $raw['exito'] ?? null;
        $ok = $explicitSuccess !== null
            ? filter_var($explicitSuccess, FILTER_VALIDATE_BOOLEAN)
            : in_array((string) $code, ['0', '0000'], true);

        $mensajeRaw = $raw['mensaje'] ?? $raw['message'] ?? $raw['descripcion'] ?? null;

        if ($ok) {
            $mensaje = ($mensajeRaw && !str_starts_with((string) $mensajeRaw, 'eyJ'))
                ? (string) $mensajeRaw
                : 'Respuesta recibida correctamente por el facturador. El estado final de SUNAT está pendiente de confirmación.';
        } else {
            $partes = [];
            if ($mensajeRaw && !str_starts_with((string) $mensajeRaw, 'eyJ')) {
                $partes[] = (string) $mensajeRaw;
            } else {
                $partes[] = 'El facturador rechazó el comprobante';
            }

            if (!empty($raw['file']) || !empty($raw['line'])) {
                $archivo = isset($raw['file']) ? basename((string) $raw['file']) : '';
                $linea = $raw['line'] ?? '';
                $partes[] = sprintf('(%s%s)', $archivo ? "archivo: {$archivo}" : '', $linea ? " línea {$linea}" : '');
            }

            if ($code !== null && $code !== 0 && $code !== '0') {
                $partes[] = "[Código: {$code}]";
            }

            if (preg_match('/duplicad|ya\\s+(fue\\s+)?emitid|correlativo.{0,40}(existe|usad|registrad)/iu', (string) $mensajeRaw)) {
                $partes[] = '- Nota: Si este comprobante ya fue emitido antes con esta serie y correlativo, el facturador no permite duplicarlo (debes usar el siguiente correlativo o descargar el ZIP generado).';
            }

            $mensaje = implode(' ', array_filter($partes));
        }

        return array_merge($raw, [
            'ok' => $ok,
            'code' => $code ?? ($ok ? 0 : 'ERROR'),
            'mensaje' => $mensaje,
        ]);
    }

    private function redactarValor(mixed $valor, array $secretos): mixed
    {
        if (is_string($valor)) {
            return $this->redactarTexto($valor, $secretos);
        }

        if (is_array($valor)) {
            foreach ($valor as $clave => $contenido) {
                $valor[$clave] = $this->redactarValor($contenido, $secretos);
            }
        }

        return $valor;
    }

    private function redactarTexto(string $texto, array $secretos): string
    {
        usort($secretos, fn ($a, $b) => strlen((string) $b) <=> strlen((string) $a));
        foreach ($secretos as $secreto) {
            $secreto = (string) $secreto;
            if (strlen($secreto) >= 4) {
                $texto = str_replace($secreto, '[REDACTADO]', $texto);
            }
        }

        return $texto;
    }

    private function simularRespuesta(Comprobante $comprobante): array
    {
        $nombre = sprintf(
            '%s-%s',
            $comprobante->serie,
            str_pad((string) $comprobante->correlativo, 8, '0', STR_PAD_LEFT)
        );

        return [
            'ok' => true,
            'code' => 0,
            'mensaje' => 'Comprobante simulado correctamente. Pendiente homologacion SUNAT para produccion.',
            'id_solicitud' => 'SIM-' . Str::upper(Str::random(10)),
            'nombre_documento' => $nombre,
            'fileZIPBASE64' => null,
        ];
    }
}
