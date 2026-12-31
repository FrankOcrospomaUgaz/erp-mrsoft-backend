<?php

namespace App\Http\Controllers;

use App\Http\Resources\ComprobanteResource;
use App\Models\Comprobante;
use App\Models\Cuota;
use App\Models\Cliente;
use App\Models\Facturador;
use App\Models\ComprobanteDetalle;
use App\Services\Facturacion\ComprobanteService;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use App\Http\Resources\CuotaResource;
class CuotaController extends Controller
{
    /**
     * Listar todas las cuotas
     */

    public function index(Request $request)
    {
        $clienteIds = $this->accessibleClienteIds($request);
        $query = Cuota::with([
            'contrato.cliente.parent_cliente.parent_cliente',
            'contrato.contratoProductoModulos.producto',
            'contrato.contratoProductoModulos.producto.modulos',
            'contrato.contratoProductoModulos.modulo',
            'pagos_cuota',
            'comprobante.cliente.contactos_clientes',
            'comprobante.detalles',
            'comprobante.facturador',
        ])
            ->when($clienteIds, function ($query) use ($clienteIds) {
                $query->whereHas('contrato', fn ($contrato) => $contrato->whereIn('cliente_id', $clienteIds));
            });

        // 🔎 Búsqueda global
        if ($request->filled('search')) {
            $search = $request->get('search');

            $query->where(function ($q) use ($search) {
                $q->where('situacion', 'ILIKE', "%{$search}%")
                    ->orWhereRaw('CAST(monto AS TEXT) ILIKE ?', ["%{$search}%"])
                    ->orWhereHas('contrato', function ($q2) use ($search) {
                        $q2->where('numero', 'ILIKE', "%{$search}%")
                            ->orWhere('tipo_contrato', 'ILIKE', "%{$search}%")
                            ->orWhereHas('cliente', function ($q3) use ($search) {
                                $q3->where('razon_social', 'ILIKE', "%{$search}%")
                                    ->orWhere('nombre_comercial', 'ILIKE', "%{$search}%")
                                    ->orWhere('ruc', 'ILIKE', "%{$search}%");
                            });
                    });
            });
        }

        // 📅 Filtros por fecha de vencimiento
        if ($request->filled('fecha_vencimiento_desde')) {
            $query->whereDate('fecha_vencimiento', '>=', $request->get('fecha_vencimiento_desde'));
        }
        if ($request->filled('fecha_vencimiento_hasta')) {
            $query->whereDate('fecha_vencimiento', '<=', $request->get('fecha_vencimiento_hasta'));
        }

        // 📅 Filtros por fecha de pago
        if ($request->filled('fecha_pago_desde')) {
            $query->whereDate('fecha_pago', '>=', $request->get('fecha_pago_desde'));
        }
        if ($request->filled('fecha_pago_hasta')) {
            $query->whereDate('fecha_pago', '<=', $request->get('fecha_pago_hasta'));
        }

        // ⚡ Filtro por situacion
        if ($request->filled('situacion')) {
            $query->where('situacion', $request->get('situacion'));
        }

        // ⚡ Filtro por contrato específico
        if ($request->filled('contrato_id')) {
            $query->where('contrato_id', $request->get('contrato_id'));
        }

        // 🏢 Filtro por cliente específico
        if ($request->filled('cliente_id')) {
            $filterClienteId = (int) $request->get('cliente_id');
            $targetClienteIds = $this->getAllSubClientIds($filterClienteId);
            $query->whereHas('contrato', fn ($q) => $q->whereIn('cliente_id', $targetClienteIds));
        }

        // 📅 Ordenamiento por defecto: de la más próxima a vencer a la más lejana
        $query->orderBy('fecha_vencimiento', 'asc');

        $cuotas = $query->paginate($request->get('per_page', 10));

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
                'from' => $cuotas->firstItem(),
                'last_page' => $cuotas->lastPage(),
                'path' => $cuotas->path(),
                'per_page' => $cuotas->perPage(),
                'to' => $cuotas->lastItem(),
                'total' => $cuotas->total(),
            ]
        ]);
    }

    /**
     * Mostrar una cuota específica
     */


    public function show(Cuota $cuota)
    {
        // Cargar todas las relaciones necesarias
        $cuota->load([
            'contrato.cliente.parent_cliente.parent_cliente',
            'contrato.contratoProductoModulos.producto',
            'contrato.contratoProductoModulos.producto.modulos',
            'contrato.contratoProductoModulos.modulo',
            'pagos_cuota',
            'comprobante.cliente.contactos_clientes',
            'comprobante.detalles',
            'comprobante.facturador',
        ]);

        if (!$this->canAccessCuota(request(), $cuota)) {
            return response()->json(['status' => 403, 'message' => 'No autorizado'], 403);
        }

        return response()->json([
            'status' => 200,
            'data' => new CuotaResource($cuota)
        ], 200);
    }


    /**
     * Registrar una nueva cuota
     */
    public function store(Request $request)
    {
        if ($request->user()?->cliente_id) {
            return response()->json(['status' => 403, 'message' => 'No autorizado'], 403);
        }

        $validator = Validator::make($request->all(), [
            'contrato_id' => 'required|exists:contratos,id',
            'monto' => 'required|numeric',
            'fecha_vencimiento' => 'required|date',
            'fecha_pago' => 'nullable|date',
            'situacion' => 'required|string|max:255',
        ]);

        if ($validator->fails()) {
            return response()->json([
                'status' => 422,
                'errors' => $validator->errors()
            ], 422);
        }

        DB::beginTransaction();

        try {
            $cuota = Cuota::create($request->all());

            DB::commit();

            return response()->json([
                'status' => 201,
                'message' => 'Cuota registrada exitosamente',
                'data' => $cuota->load(['contrato'])
            ], 201);
        } catch (\Exception $e) {
            DB::rollBack();

            return response()->json([
                'status' => 500,
                'message' => 'Error al registrar la cuota',
                'error' => $e->getMessage()
            ], 500);
        }
    }

    /**
     * Actualizar una cuota
     */
    public function update(Request $request, Cuota $cuota)
    {
        if ($request->user()?->cliente_id) {
            return response()->json(['status' => 403, 'message' => 'No autorizado'], 403);
        }

        if ($request->exists('monto')) {
            if ($cuota->situacion !== 'pendiente') {
                return response()->json(['status' => 422, 'message' => 'Solo se puede cambiar el monto de una cuota pendiente.'], 422);
            }
            if ($cuota->pagos_cuota()->exists()) {
                return response()->json(['status' => 422, 'message' => 'No se puede cambiar el monto porque esta cuota ya tiene pagos registrados.'], 422);
            }
            if (Comprobante::withTrashed()->where('cuota_id', $cuota->id)->exists()) {
                return response()->json(['status' => 422, 'message' => 'No se puede cambiar el monto porque esta cuota ya tiene una factura asociada.'], 422);
            }

            $validator = Validator::make($request->only('monto'), [
                'monto' => ['required', 'numeric', 'gt:0'],
            ]);
            if ($validator->fails()) {
                return response()->json(['status' => 422, 'errors' => $validator->errors()], 422);
            }

            $cuota->update(['monto' => $validator->validated()['monto']]);
            return response()->json([
                'status' => 200,
                'message' => 'Monto de la cuota actualizado correctamente.',
                'data' => $cuota->load(['contrato']),
            ]);
        }

        $validator = Validator::make($request->all(), [
            'contrato_id' => 'exists:contratos,id',
            'monto' => 'numeric',
            'fecha_vencimiento' => 'date',
            'fecha_pago' => 'nullable|date',
            'situacion' => 'string|max:255',
        ]);

        if ($validator->fails()) {
            return response()->json([
                'status' => 422,
                'errors' => $validator->errors()
            ], 422);
        }

        DB::beginTransaction();

        try {
            $cuota->update($request->all());

            DB::commit();

            return response()->json([
                'status' => 200,
                'message' => 'Cuota actualizada correctamente',
                'data' => $cuota->load(['contrato'])
            ], 200);
        } catch (\Exception $e) {
            DB::rollBack();

            return response()->json([
                'status' => 500,
                'message' => 'Error al actualizar la cuota',
                'error' => $e->getMessage()
            ], 500);
        }
    }

    /**
     * Eliminar una cuota
     */
    public function destroy(Cuota $cuota)
    {
        if (request()->user()?->cliente_id) {
            return response()->json(['status' => 403, 'message' => 'No autorizado'], 403);
        }

        try {
            $cuota->delete();

            return response()->json([
                'status' => 200,
                'message' => 'Cuota eliminada correctamente'
            ], 200);
        } catch (\Exception $e) {
            return response()->json([
                'status' => 500,
                'message' => 'Error al eliminar la cuota',
                'error' => $e->getMessage()
            ], 500);
        }
    }

    public function revertirPago(Cuota $cuota)
    {
        if (request()->user()?->cliente_id) {
            return response()->json(['status' => 403, 'message' => 'No autorizado'], 403);
        }

        if ($cuota->situacion !== 'pagado') {
            return response()->json(['status' => 422, 'message' => 'Solo se puede revertir una cuota pagada.'], 422);
        }

        $comprobantes = DB::transaction(function () use ($cuota) {
            $cuota = Cuota::lockForUpdate()->findOrFail($cuota->id);
            if ($cuota->situacion !== 'pagado') {
                abort(422, 'Solo se puede revertir una cuota pagada.');
            }

            $pagos = $cuota->pagos_cuota()->lockForUpdate()->get();
            $paths = $pagos->pluck('comprobante')->filter()->unique()->values()->all();
            $pagos->each->delete();
            $cuota->update(['situacion' => 'pendiente', 'fecha_pago' => null]);

            return $paths;
        });

        foreach ($comprobantes as $path) {
            Storage::disk('public')->delete($path);
        }

        return response()->json([
            'status' => 200,
            'message' => 'Pago revertido. La cuota quedó pendiente y se eliminaron sus comprobantes.',
        ]);
    }

    public function reenviarFactura(Cuota $cuota, ComprobanteService $service)
    {
        if (request()->user()?->cliente_id) {
            return response()->json(['status' => 403, 'message' => 'No autorizado'], 403);
        }

        $comprobante = Comprobante::where('cuota_id', $cuota->id)->latest()->first();

        if (!$comprobante) {
            return response()->json([
                'status' => 404,
                'message' => 'La cuota no tiene una factura asociada para reenviar.',
            ], 404);
        }

        try {
            $emitido = $service->emitir($comprobante);

            $status = $emitido->estado === 'X' ? 422 : 200;

            return response()->json([
                'status' => $status,
                'message' => $emitido->estado === 'X'
                    ? 'El facturador rechazo el reenvio: ' . $emitido->error_text
                    : 'Factura reenviada correctamente.',
                'data' => new ComprobanteResource($emitido),
            ], $status);
        } catch (\Throwable $e) {
            return response()->json([
                'status' => 500,
                'message' => 'Error al reenviar la factura.',
                'error' => $e->getMessage(),
            ], 500);
        }
    }

    public function siguienteCorrelativo(Request $request)
    {
        $serie = strtoupper($request->get('serie', 'F010'));

        $ultimoCorrelativo = (int) Comprobante::withTrashed()
            ->where('serie', $serie)
            ->max('correlativo');

        $siguienteCorrelativo = $ultimoCorrelativo + 1;

        $facturador = Facturador::where('activo', true)->first() ?? Facturador::latest()->first();

        return response()->json([
            'status' => 200,
            'data' => [
                'serie' => $serie,
                'ultimo_correlativo' => str_pad((string) $ultimoCorrelativo, 8, '0', STR_PAD_LEFT),
                'siguiente_correlativo' => str_pad((string) $siguienteCorrelativo, 8, '0', STR_PAD_LEFT),
                'facturador' => [
                    'id' => $facturador?->id,
                    'modo' => $facturador?->modo ?? 'simulacion',
                    'ruc' => $facturador?->ruc,
                    'razon_social' => $facturador?->razon_social,
                ]
            ]
        ]);
    }

    public function previewFacturaPdf(Request $request, Cuota $cuota, ComprobanteController $comprobantes)
    {
        if ($request->user()?->cliente_id) {
            return response()->json(['status' => 403, 'message' => 'No autorizado'], 403);
        }

        $validated = $request->validate([
            'serie' => ['nullable', 'string', 'size:4', 'regex:/^F\d{3}$/i'],
        ]);
        $cuota->load([
            'contrato.cliente.contactos_clientes',
            'contrato.cliente.parent_cliente.contactos_clientes',
            'contrato.cliente.parent_cliente.parent_cliente.contactos_clientes',
            'contrato.contratoProductoModulos.producto.modulos',
            'contrato.contratoProductoModulos.modulo',
        ]);
        $contrato = $cuota->contrato;
        $cliente = $contrato?->cliente;

        if (!$contrato || !$cliente) {
            return response()->json(['status' => 422, 'message' => 'La cuota no tiene un cliente y contrato válidos.'], 422);
        }
        if ($contrato->noDebeFacturarse()) {
            return response()->json(['status' => 422, 'message' => 'Este contrato está marcado como No facturado.'], 422);
        }

        $serie = strtoupper($validated['serie'] ?? 'F010');
        $facturador = Facturador::where('activo', true)->latest()->first() ?? Facturador::latest()->first();
        if (!$facturador) {
            return response()->json(['status' => 422, 'message' => 'Configura un emisor antes de previsualizar la factura.'], 422);
        }

        $fechaPeriodo = Carbon::parse($cuota->fecha_vencimiento)->locale('es');
        $nombreMes = mb_strtoupper($fechaPeriodo->translatedFormat('F'), 'UTF-8');
        $anio = $fechaPeriodo->format('Y');
        $periodo = "{$nombreMes} {$anio}";
        $periodicidad = $contrato->periodicidad_cuota === 'anual' ? 'ANUAL' : 'MENSUAL';
        $detalles = $contrato->contratoProductoModulos
            ->filter(fn ($item) => (float) $item->precio > 0)
            ->map(function ($item) use ($periodo, $periodicidad, $nombreMes, $anio) {
                $nombreModulo = $item->modulo?->nombre ?: $item->producto?->nombre ?: 'MÓDULO ' . $item->modulo_id;
                $moduloActual = $item->producto?->modulos?->first(
                    fn ($modulo) => mb_strtolower(trim($modulo->nombre)) === mb_strtolower(trim((string) $item->modulo?->nombre))
                );
                $descripcionPorDefecto = sprintf(
                    'CUOTA %s DE %s POR USO DE MÓDULO DE %s',
                    $periodicidad,
                    mb_strtoupper($periodo, 'UTF-8'),
                    mb_strtoupper($nombreModulo, 'UTF-8')
                );
                $plantilla = trim((string) ($item->modulo?->descripcion_comprobante ?? ''))
                    ?: trim((string) ($moduloActual?->descripcion_comprobante ?? ''))
                    ?: $descripcionPorDefecto;
                return [
                    'producto_id' => $item->producto_id,
                    'modulo_id' => $item->modulo_id,
                    'descripcion' => str_ireplace(['{MES}', '{AÑO}', '{ANIO}'], [$nombreMes, $anio, $anio], $plantilla),
                    'cantidad' => 1,
                    'precio_unitario' => (float) $item->precio,
                    'tipo_igv' => '10',
                    'unidad' => 'NIU',
                ];
            })->values()->all();

        if (!$detalles) {
            $detalles = [[
                'descripcion' => sprintf('Cuota del contrato %s - vencimiento %s', $contrato->numero, $cuota->fecha_vencimiento?->format('d/m/Y')),
                'cantidad' => 1,
                'precio_unitario' => (float) $cuota->monto,
                'tipo_igv' => '10',
                'unidad' => 'NIU',
            ]];
        }

        $porcentajeIgv = (float) ($facturador->porcentaje_igv ?: 18);
        $lineas = array_map(function (array $detalle) use ($porcentajeIgv) {
            $total = round($detalle['cantidad'] * $detalle['precio_unitario'], 2);
            $subtotal = round($total / (1 + $porcentajeIgv / 100), 2);
            return new ComprobanteDetalle($detalle + [
                'subtotal' => $subtotal,
                'igv' => round($total - $subtotal, 2),
                'total' => $total,
            ]);
        }, $detalles);
        $total = round(array_sum(array_map(fn ($linea) => (float) $linea->total, $lineas)), 2);
        $correlativo = (int) Comprobante::withTrashed()->where('serie', $serie)->max('correlativo') + 1;
        $comprobante = new Comprobante([
            'cliente_id' => $cliente->id,
            'contrato_id' => $contrato->id,
            'cuota_id' => $cuota->id,
            'tipo_documento' => 'F',
            'serie' => $serie,
            'correlativo' => $correlativo,
            'moneda' => 'PEN',
            'forma_pago' => 'C',
            'fecha_emision' => now(config('facturacion.timezone', 'America/Lima'))->toDateString(),
            'hora_emision' => now(config('facturacion.timezone', 'America/Lima'))->format('H:i:s'),
            'subtotal' => round(array_sum(array_map(fn ($linea) => (float) $linea->subtotal, $lineas)), 2),
            'igv' => round(array_sum(array_map(fn ($linea) => (float) $linea->igv, $lineas)), 2),
            'total' => $total,
            'estado' => 'E',
        ]);
        $comprobante->setRelation('cliente', $cliente);
        $comprobante->setRelation('detalles', new \Illuminate\Database\Eloquent\Collection($lineas));
        $comprobante->setRelation('facturador', $facturador);

        $pdfContent = $comprobantes->generarPdfBinary($comprobante, true);
        return response($pdfContent, 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => 'inline; filename="simulacion-' . $serie . '-' . str_pad((string) $correlativo, 8, '0', STR_PAD_LEFT) . '.pdf"',
        ]);
    }

    public function generarFactura(Request $request, Cuota $cuota, ComprobanteService $service)
    {
        if ($request->user()?->cliente_id) {
            return response()->json(['status' => 403, 'message' => 'No autorizado'], 403);
        }

        $cuota->loadMissing('contrato.cliente.parent_cliente.parent_cliente');
        if ($cuota->contrato?->noDebeFacturarse()) {
            return response()->json([
                'status' => 422,
                'message' => 'Este contrato está marcado como No facturado. Puede registrar pagos y controlar la deuda, pero no generar facturas.',
            ], 422);
        }

        $modo = $request->get('modo', 'sistema');

        if ($modo === 'manual') {
            return $this->generarFacturaManual($request, $cuota);
        }

        $request->validate([
            'descripcion' => ['nullable', 'string', 'max:255'],
            'serie' => ['nullable', 'string', 'size:4', 'regex:/^F\d{3}$/i'],
            'detalles' => ['nullable', 'array'],
            'detalles.*.contrato_producto_modulo_id' => ['required', 'integer'],
            'detalles.*.descripcion' => ['nullable', 'string', 'max:250'],
        ]);

        try {
            $resultado = DB::transaction(function () use ($request, $cuota, $service) {
                $cuotaBloqueada = Cuota::with([
                    'contrato.cliente',
                    'contrato.contratoProductoModulos.producto',
                    'contrato.contratoProductoModulos.producto.modulos',
                    'contrato.contratoProductoModulos.modulo',
                ])
                    ->lockForUpdate()
                    ->findOrFail($cuota->id);

                $existente = Comprobante::withTrashed()
                    ->where('cuota_id', $cuotaBloqueada->id)
                    ->first();

                if ($existente) {
                    return ['existente' => true, 'comprobante' => $existente];
                }

                $contrato = $cuotaBloqueada->contrato;
                $descripcionPredeterminada = sprintf(
                    'Cuota del contrato %s - vencimiento %s',
                    $contrato->numero,
                    optional($cuotaBloqueada->fecha_vencimiento)->format('d/m/Y')
                );
                $descripcion = trim((string) $request->input('descripcion', '')) ?: $descripcionPredeterminada;

                $serie = strtoupper($request->input('serie') ?: 'F010');
                $fechaEmision = $request->get('fecha_emision') ?: null;

                $descripcionesSolicitadas = collect($request->input('detalles', []))
                    ->keyBy(fn (array $detalle) => (int) ($detalle['contrato_producto_modulo_id'] ?? 0));
                $fechaPeriodo = Carbon::parse($cuotaBloqueada->fecha_vencimiento)->locale('es');
                $nombreMes = mb_strtoupper($fechaPeriodo->translatedFormat('F'), 'UTF-8');
                $anio = $fechaPeriodo->format('Y');
                $periodo = $nombreMes . ' ' . $anio;
                $periodicidad = $contrato->periodicidad_cuota === 'anual' ? 'ANUAL' : 'MENSUAL';

                $detallesFactura = $contrato->contratoProductoModulos
                    ->filter(fn ($item) => (float) $item->precio > 0)
                    ->map(function ($item) use ($descripcionesSolicitadas, $periodo, $periodicidad, $nombreMes, $anio) {
                        $nombreModulo = $item->modulo?->nombre
                            ?: $item->producto?->nombre
                            ?: 'MÓDULO ' . $item->modulo_id;
                        $moduloActual = $item->producto?->modulos?->first(
                            fn ($modulo) => mb_strtolower(trim($modulo->nombre)) === mb_strtolower(trim((string) $item->modulo?->nombre))
                        );
                        $descripcionPorDefecto = sprintf(
                            'CUOTA %s DE %s POR USO DE MÓDULO DE %s',
                            $periodicidad,
                            mb_strtoupper($periodo, 'UTF-8'),
                            mb_strtoupper($nombreModulo, 'UTF-8')
                        );
                        $plantilla = trim((string) ($item->modulo?->descripcion_comprobante ?? ''))
                            ?: trim((string) ($moduloActual?->descripcion_comprobante ?? ''))
                            ?: $descripcionPorDefecto;
                        $detalleSolicitado = $descripcionesSolicitadas->get((int) $item->id, []);
                        $descripcion = trim((string) ($detalleSolicitado['descripcion'] ?? ''))
                            ?: $plantilla;
                        $descripcion = str_ireplace(
                            ['{MES}', '{AÑO}', '{ANIO}'],
                            [$nombreMes, $anio, $anio],
                            $descripcion
                        );

                        return [
                            'producto_id' => $item->producto_id,
                            'modulo_id' => $item->modulo_id,
                            'descripcion' => $descripcion,
                            'cantidad' => 1,
                            'precio_unitario' => (float) $item->precio,
                            'tipo_igv' => '10',
                            'unidad' => 'NIU',
                        ];
                    })
                    ->values()
                    ->all();

                if (empty($detallesFactura)) {
                    $detallesFactura = [[
                        'descripcion' => $descripcion,
                        'cantidad' => 1,
                        'precio_unitario' => (float) $cuotaBloqueada->monto,
                        'tipo_igv' => '10',
                        'unidad' => 'NIU',
                    ]];
                }

                $comprobante = $service->crear([
                    'cliente_id' => $contrato->cliente_id,
                    'contrato_id' => $contrato->id,
                    'cuota_id' => $cuotaBloqueada->id,
                    'tipo_documento' => 'F',
                    'serie' => $serie,
                    // Recalcular en backend usando el último comprobante de esta serie.
                    'correlativo' => null,
                    'moneda' => 'PEN',
                    'forma_pago' => 'C',
                    'fecha_emision' => $fechaEmision,
                    'detalles' => $detallesFactura,
                ], false);

                return ['existente' => false, 'comprobante' => $comprobante];
            });

            if ($resultado['existente']) {
                return response()->json([
                    'status' => 409,
                    'message' => 'Esta cuenta por cobrar ya tiene una factura generada.',
                    'data' => new ComprobanteResource($resultado['comprobante']),
                ], 409);
            }

            $emitido = $service->emitir($resultado['comprobante']);

            return response()->json([
                'status' => $emitido->estado === 'X' ? 422 : 201,
                'message' => $emitido->estado === 'X'
                    ? 'La factura se genero, pero el facturador la rechazo: ' . $emitido->error_text . ' Puedes reenviar la misma factura.'
                    : 'Factura generada y enviada correctamente.',
                'data' => new ComprobanteResource($emitido),
            ], $emitido->estado === 'X' ? 422 : 201);
        } catch (\Throwable $e) {
            return response()->json([
                'status' => 500,
                'message' => 'No se pudo generar la factura: ' . $e->getMessage(),
                'error' => $e->getMessage(),
            ], 500);
        }
    }

    private function generarFacturaManual(Request $request, Cuota $cuota)
    {
        $validator = Validator::make($request->all(), [
            'serie' => 'required|string|size:4|regex:/^[FB]\d{3}$/i',
            'correlativo' => ['required', 'regex:/^\d{8}$/', 'not_in:00000000'],
            'fecha_emision' => 'nullable|date',
            'monto_total' => 'nullable|numeric|min:0',
            'tipo_documento' => 'nullable|in:F,B',
            'moneda' => 'nullable|string|in:PEN,USD,EUR',
            'forma_pago' => 'nullable|in:C',
            'subtotal' => 'nullable|numeric|min:0',
            'igv' => 'nullable|numeric|min:0',
            'receptor_documento' => 'nullable|string|max:20',
            'receptor_nombre' => 'nullable|string|max:255',
            'receptor_direccion' => 'nullable|string|max:255',
            'detalles' => 'nullable|string',
            'metadata_pdf' => 'nullable|string',
            'pdf_file' => 'nullable|file|mimes:pdf|max:10240',
        ]);

        if ($validator->fails()) {
            return response()->json([
                'status' => 422,
                'message' => 'Revisa los datos ingresados para la factura manual.',
                'errors' => $validator->errors()
            ], 422);
        }

        try {
            $comprobante = DB::transaction(function () use ($request, $cuota) {
                $existente = Comprobante::where('cuota_id', $cuota->id)->first();
                if ($existente) {
                    throw new \Exception('Esta cuota ya tiene una factura asignada.');
                }

                $cuota->load('contrato.cliente');
                $contrato = $cuota->contrato;

                $serie = strtoupper(trim($request->get('serie')));
                $correlativo = (int) $request->get('correlativo');
                $fechaEmision = $request->get('fecha_emision') ?: now()->toDateString();
                $total = (float) ($request->get('monto_total') ?: $cuota->monto);
                $tipoDocumento = strtoupper((string) $request->get('tipo_documento', str_starts_with($serie, 'B') ? 'B' : 'F'));
                $detalles = $request->filled('detalles') ? json_decode($request->get('detalles'), true) : [];
                $metadata = $request->filled('metadata_pdf') ? json_decode($request->get('metadata_pdf'), true) : [];
                if (!is_array($detalles) || !is_array($metadata)) {
                    throw new \InvalidArgumentException('Los datos extraídos del PDF no tienen un formato válido.');
                }
                foreach ($detalles as $detalle) {
                    if (!is_array($detalle) || trim((string) ($detalle['descripcion'] ?? '')) === '') {
                        throw new \InvalidArgumentException('El PDF contiene un concepto sin descripción válida.');
                    }
                }

                $facturador = Facturador::where('activo', true)->first() ?? Facturador::latest()->first();

                $pdfPath = null;
                if ($request->hasFile('pdf_file')) {
                    $file = $request->file('pdf_file');
                    $filename = sprintf('%s-%s-%s.pdf', $serie, str_pad((string)$correlativo, 8, '0', STR_PAD_LEFT), time());
                    $pdfPath = $file->storeAs('facturas_manuales', $filename, 'local');
                }

                $subtotal = $request->filled('subtotal')
                    ? (float) $request->get('subtotal')
                    : round($total / 1.18, 2);
                $igv = $request->filled('igv')
                    ? (float) $request->get('igv')
                    : round($total - $subtotal, 2);

                $comprobante = Comprobante::create([
                    'cliente_id' => $contrato->cliente_id,
                    'receptor_documento' => $request->get('receptor_documento') ?: $contrato->cliente?->ruc,
                    'receptor_nombre' => $request->get('receptor_nombre') ?: ($contrato->cliente?->razon_social ?: $contrato->cliente?->nombre_comercial),
                    'receptor_direccion' => $request->get('receptor_direccion') ?: $contrato->cliente?->direccion,
                    'contrato_id' => $contrato->id,
                    'cuota_id' => $cuota->id,
                    'facturador_id' => $facturador?->id,
                    'tipo_documento' => $tipoDocumento,
                    'serie' => $serie,
                    'correlativo' => $correlativo,
                    'moneda' => $request->get('moneda', 'PEN'),
                    'forma_pago' => 'C',
                    'fecha_emision' => $fechaEmision,
                    'hora_emision' => now()->format('H:i:s'),
                    'subtotal' => $subtotal,
                    'igv' => $igv,
                    'total' => $total,
                    'estado' => 'M', // 'M' = Manual / Registrado
                    'pdf_path' => $pdfPath,
                    'payload' => ['pdf_metadata' => $metadata],
                ]);

                if (count($detalles)) {
                    foreach ($detalles as $detalle) {
                        $comprobante->detalles()->create([
                            'descripcion' => mb_substr(trim((string) $detalle['descripcion']), 0, 255),
                            'cantidad' => max(0.01, (float) ($detalle['cantidad'] ?? 1)),
                            'precio_unitario' => max(0, (float) ($detalle['precio_unitario'] ?? $detalle['valor_unitario'] ?? 0)),
                            'subtotal' => max(0, (float) ($detalle['subtotal'] ?? 0)),
                            'igv' => max(0, (float) ($detalle['igv'] ?? 0)),
                            'total' => max(0, (float) ($detalle['total'] ?? 0)),
                            'tipo_igv' => in_array((string) ($detalle['tipo_igv'] ?? '10'), ['10', '20', '30', '40'], true) ? (string) ($detalle['tipo_igv'] ?? '10') : '10',
                            'unidad' => mb_substr((string) ($detalle['unidad'] ?? 'NIU'), 0, 8),
                        ]);
                    }
                } else {
                    $comprobante->detalles()->create([
                        'descripcion' => sprintf('Factura manual cuota contrato %s', $contrato->numero),
                        'cantidad' => 1,
                        'precio_unitario' => $total,
                        'subtotal' => $subtotal,
                        'igv' => $igv,
                        'total' => $total,
                        'tipo_igv' => '10',
                        'unidad' => 'NIU',
                    ]);
                }

                return $comprobante;
            });

            return response()->json([
                'status' => 201,
                'message' => 'Factura manual cargada y vinculada exitosamente.',
                'data' => new ComprobanteResource($comprobante->load(['cliente', 'detalles'])),
            ], 201);
        } catch (\Throwable $e) {
            return response()->json([
                'status' => 500,
                'message' => $e->getMessage(),
            ], 500);
        }
    }

    private function canAccessCuota(Request $request, Cuota $cuota): bool
    {
        $clienteIds = $this->accessibleClienteIds($request);

        return !$clienteIds || in_array((int) $cuota->contrato?->cliente_id, $clienteIds, true);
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

    private function getAllSubClientIds(int $clienteId): array
    {
        $ids = [$clienteId];
        $pending = [$clienteId];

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
}
