<?php

namespace App\Http\Controllers;

use App\Http\Resources\ComprobanteResource;
use App\Http\Resources\CuotaResource;
use App\Models\Cliente;
use App\Models\Comprobante;
use App\Models\Cuota;
use App\Models\Facturador;
use App\Services\Facturacion\ComprobanteService;
use App\Services\Facturacion\CdrInspector;
use App\Services\Facturacion\FacturadorSyncService;
use App\Services\Facturacion\SunatClient;
use Barryvdh\DomPDF\Facade\Pdf;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

use App\Services\WhatsAppService;

class ComprobanteController extends Controller
{
    public function __construct(private readonly ComprobanteService $service)
    {
    }

    public function index(Request $request)
    {
        $dateRules = [
            'fecha_inicio' => ['nullable', 'date'],
            'fecha_fin' => ['nullable', 'date'],
        ];
        if ($request->filled('fecha_inicio')) {
            $dateRules['fecha_fin'][] = 'after_or_equal:fecha_inicio';
        }
        $request->validate($dateRules);

        $search = $request->get('search');
        $perPage = (int) $request->get('per_page', 10);
        $clienteIds = $this->accessibleClienteIds($request);
        $receptorDocuments = $this->accessibleReceptorDocuments($request);

        $query = Comprobante::with([
            'cliente.contactos_clientes',
            'detalles',
            'facturador',
            'reemplazo',
            'cuota.contrato.cliente',
            'cuota.pagos_cuota',
        ])
            ->latest()
            ->when($clienteIds, fn ($query) => $query->where(function ($scope) use ($clienteIds, $receptorDocuments) {
                $scope->whereIn('cliente_id', $clienteIds)
                    ->orWhereIn('receptor_documento', $receptorDocuments)
                    ->orWhereHas('cliente', fn ($cliente) => $cliente->whereIn('ruc', $receptorDocuments))
                    ->orWhereHas('cuota.contrato', fn ($contrato) => $contrato->whereIn('cliente_id', $clienteIds));
            }))
            ->when($request->filled('fecha_inicio'), fn ($query) => $query->whereDate('fecha_emision', '>=', $request->input('fecha_inicio')))
            ->when($request->filled('fecha_fin'), fn ($query) => $query->whereDate('fecha_emision', '<=', $request->input('fecha_fin')))
            ->when($search, function ($query, $search) {
                $query->where(function ($query) use ($search) {
                    $query->where('serie', 'ILIKE', "%{$search}%")
                    ->orWhereRaw('CAST(correlativo AS TEXT) ILIKE ?', ["%{$search}%"])
                    ->orWhere('receptor_documento', 'ILIKE', "%{$search}%")
                    ->orWhere('receptor_nombre', 'ILIKE', "%{$search}%")
                    ->orWhereHas('cliente', function ($cliente) use ($search) {
                        $cliente->where('ruc', 'ILIKE', "%{$search}%")
                            ->orWhere('razon_social', 'ILIKE', "%{$search}%")
                            ->orWhere('nombre_comercial', 'ILIKE', "%{$search}%");
                    });
                });
            });

        $comprobantes = $query->paginate($perPage);

        return response()->json([
            'data' => ComprobanteResource::collection($comprobantes->items()),
            'links' => [
                'first' => $comprobantes->url(1),
                'last' => $comprobantes->url($comprobantes->lastPage()),
                'prev' => $comprobantes->previousPageUrl(),
                'next' => $comprobantes->nextPageUrl(),
            ],
            'meta' => [
                'current_page' => $comprobantes->currentPage(),
                'last_page' => $comprobantes->lastPage(),
                'per_page' => $comprobantes->perPage(),
                'total' => $comprobantes->total(),
            ],
        ]);
    }

    public function show(Request $request, $id)
    {
        $comprobante = Comprobante::with(['cliente.contactos_clientes', 'detalles', 'facturador', 'reemplazo'])->find($id);

        if (!$comprobante) {
            return response()->json(['status' => 404, 'message' => 'Comprobante no encontrado'], 404);
        }

        if (!$this->canAccessComprobante($request, $comprobante)) {
            return response()->json(['status' => 403, 'message' => 'No autorizado'], 403);
        }

        return response()->json(['status' => 200, 'data' => new ComprobanteResource($comprobante)]);
    }

    public function store(Request $request)
    {
        if ($request->user()?->cliente_id) {
            return response()->json(['status' => 403, 'message' => 'No autorizado'], 403);
        }

        $validator = $this->validator($request->all());

        if ($validator->fails()) {
            return response()->json(['status' => 422, 'errors' => $validator->errors()], 422);
        }

        $comprobante = $this->service->crear($validator->validated(), $request->boolean('emitir'));

        return response()->json([
            'status' => 201,
            'message' => 'Comprobante creado correctamente',
            'data' => new ComprobanteResource($comprobante),
        ], 201);
    }

    public function emitir(Request $request, $id)
    {
        if ($request->user()?->cliente_id) {
            return response()->json(['status' => 403, 'message' => 'No autorizado'], 403);
        }

        $comprobante = Comprobante::find($id);

        if (!$comprobante) {
            return response()->json(['status' => 404, 'message' => 'Comprobante no encontrado'], 404);
        }

        $emitido = $this->service->emitir($comprobante);

        $status = $emitido->estado === 'X' ? 422 : 200;

        return response()->json([
            'status' => $status,
            'message' => $emitido->estado === 'X'
                ? 'El facturador rechazo el comprobante: ' . $emitido->error_text
                : 'Comprobante enviado al facturador correctamente. Pendiente de confirmación de SUNAT.',
            'data' => new ComprobanteResource($emitido),
        ], $status);
    }

    public function crearNuevaFacturaConNuevoCorrelativo(Request $request, $id)
    {
        if ($request->user()?->cliente_id) {
            return response()->json(['status' => 403, 'message' => 'No autorizado'], 403);
        }

        if (!Comprobante::find($id)) {
            return response()->json(['status' => 404, 'message' => 'Comprobante no encontrado'], 404);
        }

        try {
            $nuevo = DB::transaction(function () use ($id) {
                $original = Comprobante::lockForUpdate()->findOrFail($id);
                if (!in_array($original->estado, ['R', 'I', 'V', 'X'], true)) {
                    abort(422, 'Solo se puede crear una nueva factura desde un comprobante enviado, rechazado o con error.');
                }

                $cuotaId = $original->cuota_id;
                if ($cuotaId) {
                    $cuota = Cuota::lockForUpdate()->findOrFail($cuotaId);
                } elseif ($original->contrato_id) {
                    // Si el comprobante aún no tenía cuota, vincularla solo cuando
                    // haya una única cuota pendiente del contrato por el mismo total.
                    $coincidencias = Cuota::query()
                        ->where('contrato_id', $original->contrato_id)
                        ->whereIn('situacion', ['pendiente', 'vencido'])
                        ->whereDoesntHave('comprobante')
                        ->whereRaw('ABS(cuotas.monto - ?) < 0.01', [$original->total])
                        ->whereRaw("cuotas.monto > COALESCE((SELECT SUM(pagos_cuota.monto_pagado) FROM pagos_cuota WHERE pagos_cuota.cuota_id = cuotas.id AND pagos_cuota.deleted_at IS NULL AND pagos_cuota.estado_revision = ?), 0)", ['aprobado'])
                        ->lockForUpdate()
                        ->get();
                    $cuota = $coincidencias->count() === 1 ? $coincidencias->first() : null;
                    $cuotaId = $cuota?->id;
                }

                if (!$cuotaId) {
                    abort(422, 'No se encontró una cuenta por cobrar única para asignar a la nueva factura. Asigna primero la cuenta correcta al comprobante original.');
                }

                $nuevo = $this->service->crearNuevaDesdeComprobante($original);
                if ($cuotaId) {
                    // cuota_id es único; mover el vínculo conserva la cuenta por
                    // cobrar y la asigna a la factura nueva.
                    $original->update(['cuota_id' => null]);
                    $nuevo->update([
                        'cuota_id' => $cuotaId,
                        'contrato_id' => $cuota->contrato_id,
                    ]);
                    $nuevo->refresh();
                }

                return $nuevo;
            });

            $emitido = $this->service->emitir($nuevo);
            $mensaje = $emitido->estado === 'X'
                ? 'Se creó la nueva factura ' . $emitido->serie . '-' . str_pad((string) $emitido->correlativo, 8, '0', STR_PAD_LEFT) . ', pero SUNAT/facturador la rechazó: ' . $emitido->error_text
                : 'Nueva factura ' . $emitido->serie . '-' . str_pad((string) $emitido->correlativo, 8, '0', STR_PAD_LEFT) . ' creada y enviada al contado.';

            return response()->json([
                'status' => 201,
                'message' => $mensaje,
                'cuenta_por_cobrar_asignada' => $emitido->cuota_id !== null,
                'data' => new ComprobanteResource($emitido->load(['cliente', 'detalles', 'facturador'])),
            ], 201);
        } catch (\Symfony\Component\HttpKernel\Exception\HttpException $e) {
            return response()->json(['status' => $e->getStatusCode(), 'message' => $e->getMessage()], $e->getStatusCode());
        } catch (\Throwable $e) {
            return response()->json(['status' => 500, 'message' => 'No se pudo crear la nueva factura: ' . $e->getMessage()], 500);
        }
    }

    public function update(Request $request, $id)
    {
        if ($request->user()?->cliente_id) {
            return response()->json(['status' => 403, 'message' => 'No autorizado'], 403);
        }

        $comprobante = Comprobante::find($id);
        if (!$comprobante) {
            return response()->json(['status' => 404, 'message' => 'Comprobante no encontrado'], 404);
        }

        $validator = $this->validator($request->all());
        if ($validator->fails()) {
            return response()->json(['status' => 422, 'message' => 'Revisa los datos de la factura.', 'errors' => $validator->errors()], 422);
        }

        try {
            $actualizado = $this->service->actualizar($comprobante, $validator->validated());

            return response()->json([
                'status' => 200,
                'message' => 'Factura corregida. Ya puedes reenviarla.',
                'data' => new ComprobanteResource($actualizado),
            ]);
        } catch (\Illuminate\Validation\ValidationException $e) {
            return response()->json([
                'status' => 422,
                'message' => collect($e->errors())->flatten()->first(),
                'errors' => $e->errors(),
            ], 422);
        }
    }

    public function destroy(Request $request, $id)
    {
        if ($request->user()?->cliente_id) {
            return response()->json(['status' => 403, 'message' => 'No autorizado'], 403);
        }

        $comprobante = Comprobante::find($id);
        if (!$comprobante) {
            return response()->json(['status' => 404, 'message' => 'Comprobante no encontrado'], 404);
        }

        if (in_array($comprobante->estado, ['M', 'T'], true)) {
            return response()->json([
                'status' => 422,
                'message' => 'No se puede eliminar una factura que ya fue aceptada por SUNAT. Corresponde emitir una nota de credito.',
            ], 422);
        }

        if ($comprobante->cuota_id) {
            $comprobante->cuota_id = null;
            $comprobante->save();
        }

        $comprobante->delete();

        return response()->json([
            'status' => 200,
            'message' => 'Factura eliminada correctamente. La cuota se habilito nuevamente.',
        ]);
    }

    public function asignarCuentaPorCobrar(Request $request, $id)
    {
        if ($request->user()?->cliente_id) {
            return response()->json(['status' => 403, 'message' => 'No autorizado'], 403);
        }

        $validated = $request->validate([
            'cuota_id' => ['required', 'integer', 'exists:cuotas,id'],
        ]);

        try {
            $comprobante = DB::transaction(function () use ($id, $validated) {
                $comprobante = Comprobante::lockForUpdate()->findOrFail($id);
                $cuota = Cuota::with('contrato')->lockForUpdate()->findOrFail($validated['cuota_id']);

                if (!in_array($comprobante->estado, ['M', 'T', 'R', 'I', 'V', 'X'], true)) {
                    abort(422, 'Solo se pueden asignar comprobantes enviados, rechazados, con error o aceptados por SUNAT.');
                }
                if (!in_array($cuota->situacion, ['pendiente', 'vencido'], true)) {
                    abort(422, 'Solo se pueden usar cuentas por cobrar pendientes o vencidas.');
                }
                $montoPagado = (float) $cuota->pagos_cuota()->where('estado_revision', 'aprobado')->sum('monto_pagado');
                if ($montoPagado >= (float) $cuota->monto) {
                    abort(422, 'No se puede asignar una factura a una cuenta por cobrar sin saldo pendiente.');
                }
                if (Comprobante::where('cuota_id', $cuota->id)->exists()) {
                    abort(422, 'La cuenta por cobrar ya tiene una factura asignada.');
                }
                if ($comprobante->cliente_id && (int) $cuota->contrato?->cliente_id !== (int) $comprobante->cliente_id) {
                    abort(422, 'La cuenta por cobrar seleccionada pertenece a otro cliente.');
                }

                $comprobante->update([
                    'cuota_id' => $cuota->id,
                    'contrato_id' => $cuota->contrato_id,
                ]);

                return $comprobante->fresh(['cliente', 'detalles', 'facturador']);
            });

            return response()->json([
                'status' => 200,
                'message' => 'Factura asignada a la cuenta por cobrar.',
                'data' => new ComprobanteResource($comprobante),
            ]);
        } catch (\Symfony\Component\HttpKernel\Exception\HttpException $e) {
            return response()->json(['status' => $e->getStatusCode(), 'message' => $e->getMessage()], $e->getStatusCode());
        }
    }

    public function cuentasPorCobrarDisponibles(Request $request, $id)
    {
        if ($request->user()?->cliente_id) {
            return response()->json(['status' => 403, 'message' => 'No autorizado'], 403);
        }

        $comprobante = Comprobante::findOrFail($id);
        if (!in_array($comprobante->estado, ['M', 'T', 'R', 'I', 'V', 'X'], true)) {
            return response()->json(['status' => 422, 'message' => 'El comprobante no está disponible para asignar a una cuenta por cobrar.'], 422);
        }

        $search = trim((string) $request->input('search', ''));
        $query = Cuota::with([
            'contrato.cliente.parent_cliente.parent_cliente',
            'contrato.contratoProductoModulos.producto',
            'contrato.contratoProductoModulos.modulo',
            'pagos_cuota',
            'comprobante.cliente',
            'comprobante.detalles',
            'comprobante.facturador',
        ])
            ->whereIn('situacion', ['pendiente', 'vencido'])
            ->whereDoesntHave('comprobante')
            ->when($comprobante->cuota_id, fn ($query) => $query->whereKeyNot($comprobante->cuota_id))
            ->when($comprobante->cliente_id, fn ($query) => $query->whereHas('contrato', fn ($contrato) => $contrato->where('cliente_id', $comprobante->cliente_id)))
            ->whereRaw("cuotas.monto > COALESCE((SELECT SUM(pagos_cuota.monto_pagado) FROM pagos_cuota WHERE pagos_cuota.cuota_id = cuotas.id AND pagos_cuota.deleted_at IS NULL AND pagos_cuota.estado_revision = ?), 0)", ['aprobado'])
            ->when($search !== '', function ($query) use ($search) {
                $like = "%{$search}%";
                $query->whereHas('contrato', function ($contrato) use ($like) {
                    $contrato->where('numero', 'ILIKE', $like)
                        ->orWhereHas('cliente', function ($cliente) use ($like) {
                            $match = function ($clientQuery) use ($like) {
                                $clientQuery->where('ruc', 'ILIKE', $like)
                                    ->orWhere('razon_social', 'ILIKE', $like)
                                    ->orWhere('nombre_comercial', 'ILIKE', $like);
                            };
                            $cliente->where($match)
                                ->orWhereHas('parent_cliente', $match)
                                ->orWhereHas('parent_cliente.parent_cliente', $match);
                        });
                });
            })
            ->orderBy('fecha_vencimiento');

        $cuotas = $query->paginate(min(max((int) $request->input('per_page', 20), 1), 100));

        return response()->json([
            'data' => CuotaResource::collection($cuotas->items()),
            'links' => [
                'first' => $cuotas->url(1),
                'last' => $cuotas->url($cuotas->lastPage()),
                'prev' => $cuotas->previousPageUrl(),
                'next' => $cuotas->nextPageUrl(),
            ],
            'meta' => [
                'current_page' => $cuotas->currentPage(),
                'last_page' => $cuotas->lastPage(),
                'per_page' => $cuotas->perPage(),
                'total' => $cuotas->total(),
            ],
        ]);
    }

    public function emisionMasiva(Request $request)
    {
        if ($request->user()?->cliente_id) {
            return response()->json(['status' => 403, 'message' => 'No autorizado'], 403);
        }

        $validator = $this->validator($request->all(), true);

        if ($validator->fails()) {
            return response()->json(['status' => 422, 'errors' => $validator->errors()], 422);
        }

        $resultados = $this->service->emitirMasivo($validator->validated() + [
            'emitir' => $request->boolean('emitir', true),
        ]);

        return response()->json([
            'status' => 200,
            'message' => 'Proceso masivo terminado',
            'data' => collect($resultados)->map(function ($item) {
                if (isset($item['comprobante'])) {
                    $item['comprobante'] = new ComprobanteResource($item['comprobante']);
                }

                return $item;
            })->values(),
        ]);
    }

    public function reenviarPendientes(Request $request)
    {
        if ($request->user()?->cliente_id) {
            return response()->json(['status' => 403, 'message' => 'No autorizado'], 403);
        }

        $pendientes = Comprobante::whereIn('estado', ['E', 'X'])->get();
        $resultados = [];

        foreach ($pendientes as $comprobante) {
            try {
                $emitido = $this->service->emitir($comprobante);
                $resultados[] = [
                    'id' => $comprobante->id,
                    'ok' => $emitido->estado !== 'X',
                    'message' => $emitido->estado === 'X' ? $emitido->error_text : null,
                    'comprobante' => new ComprobanteResource($emitido),
                ];
            } catch (\Throwable $e) {
                $resultados[] = [
                    'id' => $comprobante->id,
                    'ok' => false,
                    'message' => $e->getMessage(),
                ];
            }
        }

        return response()->json(['status' => 200, 'data' => $resultados]);
    }

    public function sincronizarFacturador(Request $request, FacturadorSyncService $syncService)
    {
        if ($request->user()?->cliente_id) {
            return response()->json(['status' => 403, 'message' => 'No autorizado'], 403);
        }

        $ahora = now(config('facturacion.timezone', 'America/Lima'));
        $validator = Validator::make($request->all(), [
            'fecha_inicio' => ['nullable', 'date_format:Y-m-d'],
            'fecha_fin' => ['nullable', 'date_format:Y-m-d'],
        ]);
        if ($validator->fails()) {
            return response()->json(['status' => 422, 'message' => 'El rango de fechas no es válido.', 'errors' => $validator->errors()], 422);
        }

        $fechas = $validator->validated();
        // Incluir comprobantes emitidos en días anteriores (por ejemplo, ayer
        // cuando la sincronización se ejecuta el primer día del mes).
        $fechaInicio = $fechas['fecha_inicio'] ?? $ahora->copy()->subDays(30)->toDateString();
        $fechaFin = $fechas['fecha_fin'] ?? $ahora->toDateString();
        if (Carbon::parse($fechaFin)->lt(Carbon::parse($fechaInicio))) {
            return response()->json(['status' => 422, 'message' => 'La fecha final debe ser igual o posterior a la fecha inicial.'], 422);
        }
        $resultado = $syncService->sincronizar($fechaInicio, $fechaFin);

        return response()->json([
            'status' => 200,
            'message' => 'Sincronización con el facturador completada.',
            'periodo' => ['fecha_inicio' => $fechaInicio, 'fecha_fin' => $fechaFin],
            'data' => $resultado,
        ]);
    }

    public function downloadXml(Request $request, $id)
    {
        return $this->downloadStoredFile($request, (int) $id, 'xml_path', 'xml-request.json');
    }

    public function downloadPublicXml(Request $request, $id, SunatClient $sunatClient)
    {
        $comprobante = Comprobante::with('facturador')->find($id);
        if (!$comprobante) {
            return response()->json(['status' => 404, 'message' => 'Comprobante no encontrado'], 404);
        }

        $xml = $this->obtenerXmlParaWhatsApp($comprobante, $sunatClient);
        if (!($xml['ok'] ?? false)) {
            return response()->json(['status' => 404, 'message' => $xml['mensaje'] ?? 'No se pudo recuperar el XML.'], 404);
        }

        return response($xml['content'], 200, [
            'Content-Type' => 'application/xml; charset=UTF-8',
            'Content-Disposition' => 'attachment; filename="' . basename($xml['filename']) . '"',
        ]);
    }

    public function downloadCdr(Request $request, $id)
    {
        return $this->downloadStoredFile($request, (int) $id, 'cdr_path', 'cdr-response.json');
    }

    public function downloadCdrXml(Request $request, $id, SunatClient $sunatClient)
    {
        $comprobante = Comprobante::with('facturador')->find($id);

        if (!$comprobante) {
            return response()->json(['status' => 404, 'message' => 'Comprobante no encontrado'], 404);
        }
        if (!$this->canAccessComprobante($request, $comprobante)) {
            return response()->json(['status' => 403, 'message' => 'No autorizado'], 403);
        }
        if (!in_array($comprobante->estado, ['M', 'T', 'U'], true)) {
            return response()->json(['status' => 422, 'message' => 'El CDR solo está disponible para comprobantes aceptados por SUNAT.'], 422);
        }

        $recuperacion = $this->obtenerZipCdr($comprobante, $sunatClient);
        if (!($recuperacion['ok'] ?? false)) {
            return response()->json(['status' => 404, 'message' => $recuperacion['mensaje']], 404);
        }

        $cdr = CdrInspector::extraerCdr($recuperacion['zip']);
        if (!$cdr) {
            return response()->json(['status' => 404, 'message' => 'El ZIP devuelto no contiene un XML CDR iniciado con R-.'], 404);
        }

        return response($cdr['content'], 200, [
            'Content-Type' => 'application/xml; charset=UTF-8',
            'Content-Disposition' => 'attachment; filename="' . basename($cdr['filename']) . '"',
        ]);
    }

    public function downloadZip(Request $request, $id, SunatClient $sunatClient)
    {
        $comprobante = Comprobante::with('facturador')->find($id);
        if (!$comprobante) {
            return response()->json(['status' => 404, 'message' => 'Comprobante no encontrado'], 404);
        }
        if (!$this->canAccessComprobante($request, $comprobante)) {
            return response()->json(['status' => 403, 'message' => 'No autorizado'], 403);
        }
        if (!in_array($comprobante->estado, ['M', 'T', 'U'], true)) {
            return response()->json(['status' => 422, 'message' => 'El ZIP SUNAT solo está disponible para comprobantes aceptados.'], 422);
        }

        $recuperacion = $this->obtenerZipCdr($comprobante, $sunatClient);
        if (!($recuperacion['ok'] ?? false)) {
            return response()->json(['status' => 404, 'message' => $recuperacion['mensaje']], 404);
        }

        $filename = $comprobante->serie . '-' . str_pad((string) $comprobante->correlativo, 8, '0', STR_PAD_LEFT) . '-SUNAT.zip';
        return response($recuperacion['zip'], 200, [
            'Content-Type' => 'application/zip',
            'Content-Disposition' => 'attachment; filename="' . $filename . '"',
        ]);
    }

    /** Recupera y conserva el ZIP del facturador usando el mismo endpoint que HotelHUB. */
    private function obtenerZipCdr(Comprobante $comprobante, SunatClient $sunatClient): array
    {
        $zipBinary = null;
        if ($comprobante->zip_path && Storage::disk('local')->exists($comprobante->zip_path)) {
            $zipBinary = Storage::disk('local')->get($comprobante->zip_path);
        }

        if (!is_string($zipBinary) || !CdrInspector::contieneCdr($zipBinary, $comprobante->serie, (int) $comprobante->correlativo)) {
            $zipBase64 = data_get($comprobante->sunat_response, 'fileZIPBASE64');
            $decoded = is_string($zipBase64) ? base64_decode($zipBase64, true) : false;
            $zipBinary = is_string($decoded) && CdrInspector::contieneCdr($decoded, $comprobante->serie, (int) $comprobante->correlativo)
                ? $decoded
                : null;
        }

        $zipBase64 = null;
        if (!is_string($zipBinary)) {
            if (!$comprobante->solicitud_facturador_id || !$comprobante->facturador) {
                return ['ok' => false, 'mensaje' => 'Falta el identificador o la configuración del facturador para recuperar el CDR.'];
            }

            $respuesta = $sunatClient->descargarCdr($comprobante->facturador, (string) $comprobante->solicitud_facturador_id);
            $zipBase64 = $respuesta['file_base64'] ?? null;
            $decoded = is_string($zipBase64) ? base64_decode($zipBase64, true) : false;
            if (!($respuesta['ok'] ?? false) || !is_string($decoded)) {
                return ['ok' => false, 'mensaje' => $respuesta['mensaje'] ?? 'El facturador aún no tiene un CDR disponible para esta factura.'];
            }
            if (!CdrInspector::contieneCdr($decoded, $comprobante->serie, (int) $comprobante->correlativo)) {
                return ['ok' => false, 'mensaje' => 'El ZIP devuelto por el facturador no contiene un XML CDR iniciado con R-.'];
            }
            $zipBinary = $decoded;
        }

        $path = sprintf('facturacion/%s-%08d/sunat.zip', $comprobante->serie, $comprobante->correlativo);
        Storage::disk('local')->put($path, $zipBinary);
        $actualizacion = ['zip_path' => $path];
        if (is_string($zipBase64)) {
            $actualizacion['sunat_response'] = array_merge($comprobante->sunat_response ?? [], ['fileZIPBASE64' => $zipBase64]);
        }
        $comprobante->update($actualizacion);

        return ['ok' => true, 'zip' => $zipBinary];
    }

    private function obtenerXmlParaWhatsApp(Comprobante $comprobante, SunatClient $sunatClient): array
    {
        $zip = $this->obtenerZipCdr($comprobante, $sunatClient);
        if (!($zip['ok'] ?? false)) {
            return $zip;
        }

        $xml = CdrInspector::extraerXmlEmitido($zip['zip']);
        if (!$xml) {
            return ['ok' => false, 'mensaje' => 'El ZIP del facturador no contiene el XML original del comprobante.'];
        }

        return ['ok' => true] + $xml;
    }

    private function urlDescargaXmlParaWhatsApp(Request $request, Comprobante $comprobante): string
    {
        $rutaFirmada = \Illuminate\Support\Facades\URL::temporarySignedRoute(
            'comprobantes.public-xml',
            now()->addDays(30),
            ['id' => $comprobante->id],
            false
        );

        return $request->getSchemeAndHttpHost() . $rutaFirmada;
    }

    public function pdf(Request $request, $id)
    {
        $comprobante = Comprobante::with([
            'cliente.contactos_clientes',
            'detalles.producto',
            'detalles.modulo',
            'facturador',
        ])->find($id);

        if (!$comprobante) {
            return response()->json(['status' => 404, 'message' => 'Comprobante no encontrado'], 404);
        }

        if (!$this->canAccessComprobante($request, $comprobante)) {
            return response()->json(['status' => 403, 'message' => 'No autorizado'], 403);
        }

        $pdfContent = $this->generarPdfBinary($comprobante);

        return response($pdfContent, 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => 'inline; filename="comprobante-' . $comprobante->serie . '-' . str_pad((string) $comprobante->correlativo, 8, '0', STR_PAD_LEFT) . '.pdf"',
        ]);
    }

    public function generarPdfBinary(Comprobante $comprobante, bool $simulacion = false): string
    {
        $facturador = $comprobante->facturador
            ?? Facturador::where('activo', true)->latest()->first()
            ?? Facturador::latest()->first();

        $cliente = $comprobante->cliente;
        $contacto = $cliente?->contactos_clientes?->first();
        $tipoDocumento = match ($comprobante->tipo_documento) {
            'F' => 'FACTURA ELECTRÓNICA',
            'B' => 'BOLETA DE VENTA ELECTRÓNICA',
            'C' => 'NOTA DE CRÉDITO ELECTRÓNICA',
            'D' => 'NOTA DE DÉBITO ELECTRÓNICA',
            default => 'COMPROBANTE ELECTRONICO',
        };
        $rucEmisor = preg_replace('/\D+/', '', (string) ($facturador?->ruc ?? ''));
        $documentoReceptor = (string) ($comprobante->receptor_documento ?: $cliente?->ruc ?: $contacto?->dni ?: '');
        $tipoDocumentoReceptor = strlen(preg_replace('/\D+/', '', $documentoReceptor) ?? '') === 11
            ? '6'
            : (strlen(preg_replace('/\D+/', '', $documentoReceptor) ?? '') === 8 ? '1' : '0');
        $codigoDocumento = match ($comprobante->tipo_documento) {
            'F' => '01',
            'B' => '03',
            'C' => '07',
            'D' => '08',
            default => '00',
        };
        $qrPayload = implode('|', [
            $rucEmisor,
            $codigoDocumento,
            (string) $comprobante->serie,
            (string) $comprobante->correlativo,
            number_format((float) $comprobante->igv, 2, '.', ''),
            number_format((float) $comprobante->total, 2, '.', ''),
            optional($comprobante->fecha_emision)->format('Y-m-d'),
            $tipoDocumentoReceptor,
            preg_replace('/\D+/', '', $documentoReceptor) ?? '',
            '',
        ]);
        $qrCodeDataUri = null;
        if ($rucEmisor !== '' && !$simulacion) {
            try {
                $renderer = new \BaconQrCode\Renderer\GDLibRenderer(160, 1, 'png');
                $qrPng = (new \BaconQrCode\Writer($renderer))->writeString($qrPayload);
                $qrCodeDataUri = 'data:image/png;base64,' . base64_encode($qrPng);
            } catch (\Throwable $exception) {
                report($exception);
            }
        }
        $logoDataUri = null;
        $logoPath = public_path('img/logo.png');
        if (is_file($logoPath)) {
            $logoContents = file_get_contents($logoPath);
            if ($logoContents !== false) {
                $logoDataUri = 'data:image/png;base64,' . base64_encode($logoContents);
            }
        }
        $pdf = Pdf::loadView('pdf.comprobante', [
            'comprobante' => $comprobante,
            'facturador' => $facturador,
            'cliente' => $cliente,
            'contacto' => $contacto,
            'tipoDocumento' => $tipoDocumento,
            'numeroComprobante' => $comprobante->serie . '-' . str_pad((string) $comprobante->correlativo, 8, '0', STR_PAD_LEFT),
            'monedaSimbolo' => strtoupper((string) $comprobante->moneda) === 'USD' ? '$' : 'S/',
            'formaPago' => $comprobante->forma_pago === 'D' ? 'CREDITO' : 'CONTADO',
            'importeEnLetras' => $this->importeEnLetras($comprobante),
            'qrCodeDataUri' => $qrCodeDataUri,
            'logoDataUri' => $logoDataUri,
            'simulacion' => $simulacion,
        ])->setPaper('a4');

        return $pdf->output();
    }

    private function importeEnLetras(Comprobante $comprobante): string
    {
        $total = round((float) $comprobante->total, 2);
        $entero = (int) floor($total);
        $centimos = (int) round(($total - $entero) * 100);
        if ($centimos === 100) {
            $entero++;
            $centimos = 0;
        }

        $letras = (string) $entero;
        if (class_exists(\NumberFormatter::class)) {
            $formatter = new \NumberFormatter('es_PE', \NumberFormatter::SPELLOUT);
            $letras = (string) $formatter->format($entero);
        } else {
            $letras = $this->numeroEnPalabras($entero);
        }
        $letras = preg_replace('/veintiuno$/u', 'veintiún', $letras) ?: $letras;
        $letras = preg_replace('/ y uno$/u', ' y un', $letras) ?: $letras;
        $letras = preg_replace('/uno$/u', 'un', $letras) ?: $letras;

        $moneda = strtoupper((string) $comprobante->moneda) === 'USD' ? 'DÓLARES' : 'SOLES';
        if ($entero === 1) {
            $moneda = strtoupper((string) $comprobante->moneda) === 'USD' ? 'DÓLAR' : 'SOL';
        }

        return mb_strtoupper(trim($letras) . ' CON ' . str_pad((string) $centimos, 2, '0', STR_PAD_LEFT) . '/100 ' . $moneda, 'UTF-8');
    }

    private function numeroEnPalabras(int $numero): string
    {
        $unidades = [
            'cero', 'uno', 'dos', 'tres', 'cuatro', 'cinco', 'seis', 'siete', 'ocho', 'nueve',
            'diez', 'once', 'doce', 'trece', 'catorce', 'quince', 'dieciséis', 'diecisiete',
            'dieciocho', 'diecinueve', 'veinte', 'veintiuno', 'veintidós', 'veintitrés',
            'veinticuatro', 'veinticinco', 'veintiséis', 'veintisiete', 'veintiocho', 'veintinueve',
        ];
        $decenas = [30 => 'treinta', 40 => 'cuarenta', 50 => 'cincuenta', 60 => 'sesenta', 70 => 'setenta', 80 => 'ochenta', 90 => 'noventa'];
        $centenas = [200 => 'doscientos', 300 => 'trescientos', 400 => 'cuatrocientos', 500 => 'quinientos', 600 => 'seiscientos', 700 => 'setecientos', 800 => 'ochocientos', 900 => 'novecientos'];

        if ($numero < 30) return $unidades[$numero];
        if ($numero < 100) {
            $decena = intdiv($numero, 10) * 10;
            return $decenas[$decena] . ($numero % 10 ? ' y ' . $unidades[$numero % 10] : '');
        }
        if ($numero < 1000) {
            $centena = intdiv($numero, 100) * 100;
            if ($numero === 100) return 'cien';
            $nombre = $centena === 100 ? 'ciento' : $centenas[$centena];
            return $nombre . ($numero % 100 ? ' ' . $this->numeroEnPalabras($numero % 100) : '');
        }
        if ($numero < 1_000_000) {
            $miles = intdiv($numero, 1000);
            return ($miles === 1 ? '' : $this->numeroEnPalabras($miles) . ' ') . 'mil'
                . ($numero % 1000 ? ' ' . $this->numeroEnPalabras($numero % 1000) : '');
        }

        $millones = intdiv($numero, 1_000_000);
        return ($millones === 1 ? 'un millón' : $this->numeroEnPalabras($millones) . ' millones')
            . ($numero % 1_000_000 ? ' ' . $this->numeroEnPalabras($numero % 1_000_000) : '');
    }

    public function enviarWhatsApp(Request $request, $id, WhatsAppService $whatsAppService)
    {
        $comprobante = Comprobante::with(['cliente.contactos_clientes', 'facturador'])->find($id);

        if (!$comprobante) {
            return response()->json(['status' => 404, 'message' => 'Comprobante no encontrado'], 404);
        }

        if (!$this->canAccessComprobante($request, $comprobante)) {
            return response()->json(['status' => 403, 'message' => 'No autorizado'], 403);
        }

        $celular = $request->get('celular');
        if (empty($celular)) {
            $contacto = $comprobante->cliente?->contactos_clientes?->first();
            $celular = $contacto?->telefono ?? $contacto?->celular ?? $comprobante->cliente?->telefono ?? null;
        }

        if (empty($celular)) {
            return response()->json([
                'status' => 422,
                'message' => 'El cliente no tiene un número de celular registrado.',
            ], 422);
        }

        try {
            $pdfBinary = $this->generarPdfBinary($comprobante);
            $xmlDownloadUrl = $this->urlDescargaXmlParaWhatsApp($request, $comprobante);
            $resultado = $whatsAppService->enviarComprobante(
                $comprobante,
                $pdfBinary,
                $xmlDownloadUrl,
                $celular
            );

            if ($resultado['success']) {
                $comprobante->update([
                    'estado_envio_cliente' => 'enviado',
                    'fecha_envio_cliente' => now(),
                    'celular_envio_cliente' => $celular,
                    'error_envio_cliente' => null,
                ]);

                return response()->json([
                    'status' => 200,
                    'message' => 'Comprobante enviado exitosamente por WhatsApp.',
                    'data' => new ComprobanteResource($comprobante->fresh()),
                ]);
            } else {
                $comprobante->update([
                    'estado_envio_cliente' => 'error',
                    'error_envio_cliente' => $resultado['error'] ?? 'Error al enviar por WhatsApp',
                ]);

                return response()->json([
                    'status' => 400,
                    'message' => $resultado['error'] ?? 'No se pudo enviar el mensaje por WhatsApp.',
                    'data' => new ComprobanteResource($comprobante->fresh()),
                ], 400);
            }
        } catch (\Throwable $e) {
            $comprobante->update([
                'estado_envio_cliente' => 'error',
                'error_envio_cliente' => $e->getMessage(),
            ]);

            return response()->json([
                'status' => 500,
                'message' => 'Error al procesar el envío por WhatsApp: ' . $e->getMessage(),
            ], 500);
        }
    }

    public function envioMasivoWhatsApp(Request $request, WhatsAppService $whatsAppService)
    {
        $this->denyCliente($request);

        $comprobantes = Comprobante::with(['cliente.contactos_clientes', 'facturador'])
            ->where(function ($q) {
                $q->whereNull('estado_envio_cliente')
                  ->orWhereIn('estado_envio_cliente', ['pendiente', 'error']);
            })
            ->whereNull('deleted_at')
            ->get();

        if ($comprobantes->isEmpty()) {
            return response()->json([
                'status' => 200,
                'message' => 'No hay comprobantes pendientes de notificación.',
                'data' => ['totales' => 0, 'enviados' => 0, 'fallidos' => 0],
            ]);
        }

        $enviados = 0;
        $fallidos = 0;
        $detalles = [];

        foreach ($comprobantes as $comprobante) {
            $contacto = $comprobante->cliente?->contactos_clientes?->first();
            $celular = $contacto?->telefono ?? $contacto?->celular ?? $comprobante->cliente?->telefono ?? null;

            if (empty($celular)) {
                $comprobante->update([
                    'estado_envio_cliente' => 'error',
                    'error_envio_cliente' => 'Cliente sin número telefónico registrado.',
                ]);
                $fallidos++;
                $detalles[] = [
                    'id' => $comprobante->id,
                    'numero' => $comprobante->serie . '-' . str_pad((string) $comprobante->correlativo, 8, '0', STR_PAD_LEFT),
                    'estado' => 'error',
                    'motivo' => 'Sin número telefónico',
                ];
                continue;
            }

            try {
                $pdfBinary = $this->generarPdfBinary($comprobante);
                $xmlDownloadUrl = $this->urlDescargaXmlParaWhatsApp($request, $comprobante);
                $resultado = $whatsAppService->enviarComprobante(
                    $comprobante,
                    $pdfBinary,
                    $xmlDownloadUrl,
                    $celular
                );

                if ($resultado['success']) {
                    $comprobante->update([
                        'estado_envio_cliente' => 'enviado',
                        'fecha_envio_cliente' => now(),
                        'celular_envio_cliente' => $celular,
                        'error_envio_cliente' => null,
                    ]);
                    $enviados++;
                    $detalles[] = [
                        'id' => $comprobante->id,
                        'numero' => $comprobante->serie . '-' . str_pad((string) $comprobante->correlativo, 8, '0', STR_PAD_LEFT),
                        'estado' => 'enviado',
                    ];
                } else {
                    $comprobante->update([
                        'estado_envio_cliente' => 'error',
                        'error_envio_cliente' => $resultado['error'] ?? 'Fallo envío WhatsApp',
                    ]);
                    $fallidos++;
                    $detalles[] = [
                        'id' => $comprobante->id,
                        'numero' => $comprobante->serie . '-' . str_pad((string) $comprobante->correlativo, 8, '0', STR_PAD_LEFT),
                        'estado' => 'error',
                        'motivo' => $resultado['error'] ?? 'Fallo envío',
                    ];
                }
            } catch (\Throwable $e) {
                $comprobante->update([
                    'estado_envio_cliente' => 'error',
                    'error_envio_cliente' => $e->getMessage(),
                ]);
                $fallidos++;
                $detalles[] = [
                    'id' => $comprobante->id,
                    'numero' => $comprobante->serie . '-' . str_pad((string) $comprobante->correlativo, 8, '0', STR_PAD_LEFT),
                    'estado' => 'error',
                    'motivo' => $e->getMessage(),
                ];
            }
        }

        return response()->json([
            'status' => 200,
            'message' => "Envío masivo por WhatsApp completado. Enviados: {$enviados}, Fallidos: {$fallidos}.",
            'data' => [
                'totales' => count($comprobantes),
                'enviados' => $enviados,
                'fallidos' => $fallidos,
                'detalles' => $detalles,
            ],
        ]);
    }

    private function validator(array $data, bool $masivo = false)
    {
        return Validator::make($data, [
            'cliente_id' => array_merge(['nullable', 'integer', 'exists:clientes,id'], $masivo ? [] : ['required_without:receptor_documento']),
            'receptor_documento' => ['nullable', 'required_without:cliente_id', 'regex:/^\d{8,11}$/'],
            'receptor_nombre' => ['nullable', 'string', 'max:255'],
            'receptor_direccion' => ['nullable', 'string', 'max:255'],
            'cliente_ids' => [$masivo ? 'required' : 'nullable', 'array'],
            'cliente_ids.*' => ['integer', 'exists:clientes,id'],
            'contrato_id' => ['nullable', 'integer', 'exists:contratos,id'],
            'cuota_id' => ['nullable', 'integer', 'exists:cuotas,id'],
            'facturador_id' => ['nullable', 'integer', 'exists:facturadores,id'],
            'tipo_documento' => ['required', Rule::in(['F', 'B'])],
            'serie' => ['nullable', 'string', 'size:4', 'regex:/^[FB]\d{3}$/'],
            'correlativo' => ['nullable', 'regex:/^\d{8}$/', 'not_in:00000000'],
            'moneda' => ['nullable', 'string', 'size:3'],
            'forma_pago' => ['nullable', Rule::in(['C'])],
            'fecha_emision' => ['nullable', 'date'],
            'emitir' => ['nullable', 'boolean'],
            'detalles' => ['required', 'array', 'min:1'],
            'detalles.*.producto_id' => ['nullable', 'integer', 'exists:productos,id'],
            'detalles.*.modulo_id' => ['nullable', 'integer', 'exists:modulos,id'],
            'detalles.*.descripcion' => ['required', 'string', 'max:255'],
            'detalles.*.cantidad' => ['required', 'numeric', 'gt:0'],
            'detalles.*.precio_unitario' => ['required', 'numeric', 'gt:0'],
            'detalles.*.tipo_igv' => ['nullable', 'string', 'max:4'],
            'detalles.*.unidad' => ['nullable', 'string', 'max:8'],
        ], [
            'cliente_ids.required' => 'Debe seleccionar al menos un cliente.',
            'detalles.required' => 'Debe registrar al menos un detalle.',
            'detalles.*.descripcion.required' => 'La descripcion del detalle es obligatoria.',
        ]);
    }

    private function downloadStoredFile(Request $request, int $id, string $field, string $filename)
    {
        $comprobante = Comprobante::find($id);

        if ($comprobante && !$this->canAccessComprobante($request, $comprobante)) {
            return response()->json(['status' => 403, 'message' => 'No autorizado'], 403);
        }

        if (!$comprobante) {
            return response()->json(['status' => 404, 'message' => 'Comprobante no encontrado'], 404);
        }

        if ($field === 'zip_path') {
            $formattedName = $comprobante->serie . '-' . str_pad((string) $comprobante->correlativo, 8, '0', STR_PAD_LEFT) . '-SUNAT.zip';

            if ($comprobante->zip_path && Storage::disk('local')->exists($comprobante->zip_path)) {
                return Storage::disk('local')->download($comprobante->zip_path, $formattedName);
            }

            if (!empty($comprobante->sunat_response['fileZIPBASE64'])) {
                $zip = base64_decode((string) $comprobante->sunat_response['fileZIPBASE64'], true);
                if ($zip !== false) {
                    $base = 'facturacion/' . $comprobante->serie . '-' . str_pad((string) $comprobante->correlativo, 8, '0', STR_PAD_LEFT);
                    $path = $base . '/sunat.zip';
                    Storage::disk('local')->put($path, $zip);
                    $comprobante->update(['zip_path' => $path]);
                    return Storage::disk('local')->download($path, $formattedName);
                }
            }
        }

        if (!$comprobante->{$field} || !Storage::disk('local')->exists($comprobante->{$field})) {
            return response()->json(['status' => 404, 'message' => 'Archivo no encontrado'], 404);
        }

        return Storage::disk('local')->download($comprobante->{$field}, $filename);
    }

    private function canAccessComprobante(Request $request, Comprobante $comprobante): bool
    {
        $clienteIds = $this->accessibleClienteIds($request);
        $receptorDocument = preg_replace(
            '/\D/',
            '',
            (string) ($comprobante->cliente?->ruc ?: $comprobante->receptor_documento)
        );
        $receptorDocuments = $this->accessibleReceptorDocuments($request);

        if (!$clienteIds || in_array((int) $comprobante->cliente_id, $clienteIds, true)) {
            return true;
        }

        if ($receptorDocument !== '' && in_array($receptorDocument, $receptorDocuments, true)) {
            return true;
        }

        return $comprobante->cuota_id !== null
            && Cuota::whereKey($comprobante->cuota_id)
                ->whereHas('contrato', fn ($contrato) => $contrato->whereIn('cliente_id', $clienteIds))
                ->exists();
    }

    private function accessibleClienteIds(Request $request): array
    {
        $clienteId = $request->user()?->cliente_id;

        if (!$clienteId) {
            return [];
        }

        $ids = [(int) $clienteId];
        $pending = [(int) $clienteId];

        while (!empty($pending)) {
            $children = Cliente::query()
                ->whereIn('parent_cliente_id', $pending)
                ->pluck('id')
                ->map(fn ($id) => (int) $id)
                ->all();

            $children = array_values(array_diff($children, $ids));
            $ids = array_values(array_unique(array_merge($ids, $children)));
            $pending = $children;
        }

        return $ids;
    }

    /**
     * RUC/DNI documents belonging to this portal account and its child clients.
     * Free invoices can be issued without cliente_id, so the document number is
     * also needed to list them and authorize their generated PDFs.
     */
    private function accessibleReceptorDocuments(Request $request): array
    {
        $clienteIds = $this->accessibleClienteIds($request);

        if (!$clienteIds) {
            return [];
        }

        return Cliente::query()
            ->whereIn('id', $clienteIds)
            ->pluck('ruc')
            ->map(fn ($document) => preg_replace('/\D/', '', (string) $document))
            ->filter(fn ($document) => $document !== '')
            ->unique()
            ->values()
            ->all();
    }
}
