<?php

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;
use App\Http\Controllers\AuthController;
use App\Http\Middleware\AdminOnly;
use App\Http\Middleware\VerifySaasSignature;

/*
|--------------------------------------------------------------------------
| API Routes
|--------------------------------------------------------------------------
|
| Here is where you can register API routes for your application. These
| routes are loaded by the RouteServiceProvider and all of them will
| be assigned to the "api" middleware group. Make something great!
|
*/
Route::post('/login', [AuthController::class, 'login']);
Route::post('/webhooks/kuti', [App\Http\Controllers\KutiWebhookController::class, 'handle']);
Route::post('/integrations/hotelhub/notices', [App\Http\Controllers\SaasIntegrationController::class, 'notices'])->middleware(VerifySaasSignature::class);
Route::middleware('auth:sanctum')->get('/authenticate', [AuthController::class, 'authenticate']);
Route::get('public/comprobantes/{id}/xml', [App\Http\Controllers\ComprobanteController::class, 'downloadPublicXml'])
    ->middleware('signed:relative')
    ->name('comprobantes.public-xml');

Route::middleware('auth:sanctum')->group(function () {
    Route::get('/me', [AuthController::class, 'me']);
    Route::post('/logout', [AuthController::class, 'logout']);
    Route::post('/auth/change-password', [AuthController::class, 'changePassword']);
    Route::get('comprobantes/{id}/pdf', [App\Http\Controllers\ComprobanteController::class, 'pdf']);
    Route::get('comprobantes/{id}/download-xml', [App\Http\Controllers\ComprobanteController::class, 'downloadXml']);
    Route::get('comprobantes/{id}/download-cdr', [App\Http\Controllers\ComprobanteController::class, 'downloadCdr']);
    Route::get('comprobantes/{id}/download-cdr-xml', [App\Http\Controllers\ComprobanteController::class, 'downloadCdrXml']);
    Route::get('comprobantes/{id}/download-zip', [App\Http\Controllers\ComprobanteController::class, 'downloadZip']);
    Route::apiResource('comprobantes', App\Http\Controllers\ComprobanteController::class)->only(['index', 'show']);
    Route::get('contratos/siguiente-numero', [App\Http\Controllers\ContratoController::class, 'siguienteNumero']);
    Route::get('contratos/vigentes', [App\Http\Controllers\ContratoController::class, 'vigentes']);
    Route::get('contratos/{id}/pdf', [App\Http\Controllers\ContratoController::class, 'pdf']);
    Route::get('contratos/{id}/word', [App\Http\Controllers\ContratoController::class, 'word']);
    Route::get('contratos/{contrato}/documentos', [App\Http\Controllers\ContratoDocumentoController::class, 'index']);
    Route::get('documentos-contrato/{documento}/descargar', [App\Http\Controllers\ContratoDocumentoController::class, 'download']);
    Route::apiResource('contratos', App\Http\Controllers\ContratoController::class)->only(['index', 'show']);
    Route::post('contratos/{id}/firmar-cliente', [App\Http\Controllers\ContratoController::class, 'firmarCliente']);
    Route::put('contratos/{id}/acta-variables', [App\Http\Controllers\ContratoController::class, 'saveActaVariables']);
    Route::middleware(AdminOnly::class)->get('cuotas/siguiente-correlativo', [App\Http\Controllers\CuotaController::class, 'siguienteCorrelativo']);
    Route::apiResource('cuotas', App\Http\Controllers\CuotaController::class)->only(['index', 'show']);
    Route::post('cuotas/{cuota}/kuti-checkout', [App\Http\Controllers\KutiPaymentController::class, 'checkout']);
    Route::post('cuotas/{cuota}/kuti-confirm', [App\Http\Controllers\KutiPaymentController::class, 'confirm']);
    Route::post('cuotas/{cuota}/pago-manual', [App\Http\Controllers\PagoCuotumController::class, 'storeManual']);
    Route::post('cuotas/{cuota}/pago-manual/reenviar-aviso', [App\Http\Controllers\PagoCuotumController::class, 'resendManualNotification']);
    Route::post('contratos/{contrato}/kuti-subscription', [App\Http\Controllers\KutiSubscriptionController::class, 'store']);
    Route::get('productos/{id}/formato-alta/pdf', [App\Http\Controllers\ProductoController::class, 'pdfFormatoAlta']);
    Route::post('productos/{id}/formato-alta/acta-pdf', [App\Http\Controllers\ProductoController::class, 'pdfActaFormatoAlta']);

    Route::middleware(AdminOnly::class)->group(function () {
        Route::get('saas/hotelhub/branches', [App\Http\Controllers\SaasIntegrationController::class, 'branches']);
        Route::get('saas/hotelhub/alerts', [App\Http\Controllers\SaasIntegrationController::class, 'alerts']);
        Route::post('saas/hotelhub/branches', [App\Http\Controllers\SaasIntegrationController::class, 'storeBranch']);
        Route::patch('saas/hotelhub/branches/{branch}/status', [App\Http\Controllers\SaasIntegrationController::class, 'setBranchStatus']);
        Route::get('saas/payment-notice-settings', [App\Http\Controllers\SaasIntegrationController::class, 'settings']);
        Route::put('saas/payment-notice-settings', [App\Http\Controllers\SaasIntegrationController::class, 'updateSettings']);
        Route::get('reportes/opciones', [App\Http\Controllers\ReportController::class, 'options']);
        Route::get('reportes/{type}', [App\Http\Controllers\ReportController::class, 'show']);
        Route::get('reportes/{type}/excel', [App\Http\Controllers\ReportController::class, 'excel']);
        Route::get('reportes/{type}/pdf', [App\Http\Controllers\ReportController::class, 'pdf']);
        Route::get('/dashboard/resumen', [App\Http\Controllers\DashboardController::class, 'resumen']);
        Route::apiResource('tipo-usuarios', App\Http\Controllers\TipoUsuarioController::class);
        Route::apiResource('tipos-local', App\Http\Controllers\TipoLocalController::class);
        Route::apiResource('usuarios', App\Http\Controllers\UsuarioController::class);
        Route::get('productos/{id}/formato-alta', [App\Http\Controllers\ProductoController::class, 'getFormatoAlta']);
        Route::put('productos/{id}/formato-alta', [App\Http\Controllers\ProductoController::class, 'updateFormatoAlta']);
        Route::apiResource('productos', App\Http\Controllers\ProductoController::class);
        Route::apiResource('producto-modulos', App\Http\Controllers\ProductoModuloController::class);
        Route::post('comprobantes/emision-masiva', [App\Http\Controllers\ComprobanteController::class, 'emisionMasiva']);
        Route::post('comprobantes/reenviar-pendientes', [App\Http\Controllers\ComprobanteController::class, 'reenviarPendientes']);
        Route::post('comprobantes/sincronizar-facturador', [App\Http\Controllers\ComprobanteController::class, 'sincronizarFacturador']);
        Route::post('comprobantes/envio-masivo-whatsapp', [App\Http\Controllers\ComprobanteController::class, 'envioMasivoWhatsApp']);
        Route::get('comprobantes/{id}/cuentas-por-cobrar-disponibles', [App\Http\Controllers\ComprobanteController::class, 'cuentasPorCobrarDisponibles']);
        Route::post('comprobantes/{id}/asignar-cuenta-por-cobrar', [App\Http\Controllers\ComprobanteController::class, 'asignarCuentaPorCobrar']);
        Route::post('comprobantes/{id}/enviar-whatsapp', [App\Http\Controllers\ComprobanteController::class, 'enviarWhatsApp']);
        Route::post('comprobantes/{id}/emitir', [App\Http\Controllers\ComprobanteController::class, 'emitir']);
        Route::post('comprobantes/{id}/nueva-factura-correlativo', [App\Http\Controllers\ComprobanteController::class, 'crearNuevaFacturaConNuevoCorrelativo']);
        Route::apiResource('comprobantes', App\Http\Controllers\ComprobanteController::class)->only(['store', 'update', 'destroy']);
        Route::get('facturadores/activo', [App\Http\Controllers\FacturadorController::class, 'activo']);
        Route::match(['post', 'put'], 'facturadores/activo', [App\Http\Controllers\FacturadorController::class, 'guardarActivo']);
        Route::apiResource('facturadores', App\Http\Controllers\FacturadorController::class);
        Route::get('clientes/consulta-ruc/{ruc}', [App\Http\Controllers\ClienteController::class, 'consultarRuc']);
        Route::get('clientes/consulta-dni/{dni}', [App\Http\Controllers\ClienteController::class, 'consultarDni']);
        Route::get('clientes/{id}/portal-user', [App\Http\Controllers\ClienteController::class, 'portalUser']);
        Route::match(['post', 'put'], 'clientes/{id}/portal-user', [App\Http\Controllers\ClienteController::class, 'savePortalUser']);
        Route::post('clientes/{id}/portal-user/send-credentials', [App\Http\Controllers\ClienteController::class, 'sendPortalUserCredentials']);
        Route::post('clientes/{id}/portal-user/reset-password', [App\Http\Controllers\ClienteController::class, 'resetPortalUserPassword']);
        Route::apiResource('clientes', App\Http\Controllers\ClienteController::class);
        Route::get('clientes/{id}/sucursales', [App\Http\Controllers\ClienteController::class, 'sucursalesPorCliente']);
        Route::apiResource('pagos', App\Http\Controllers\PagoCuotumController::class);
        Route::post('pagos/{pago}/aprobar', [App\Http\Controllers\PagoCuotumController::class, 'approve']);
        Route::post('pagos/{pago}/rechazar', [App\Http\Controllers\PagoCuotumController::class, 'reject']);
        Route::get('pagos/{pago}/comprobante', [App\Http\Controllers\PagoCuotumController::class, 'mostrarComprobante']);
        Route::get('configuracion/notificaciones-pagos', [App\Http\Controllers\ConfiguracionController::class, 'paymentNotifications']);
        Route::put('configuracion/notificaciones-pagos', [App\Http\Controllers\ConfiguracionController::class, 'updatePaymentNotifications']);
        Route::get('contactos/buscar-dni/{dni}', [App\Http\Controllers\ContactoController::class, 'buscarPorDni']);
        Route::apiResource('contactos', App\Http\Controllers\ContactoController::class)->only(['index', 'show', 'update', 'destroy']);
        Route::post('contratos/{id}/firmas', [App\Http\Controllers\ContratoController::class, 'guardarFirmas']);
        Route::apiResource('contratos', App\Http\Controllers\ContratoController::class)->only(['store', 'update', 'destroy']);
        Route::post('contratos/{contrato}/documentos', [App\Http\Controllers\ContratoDocumentoController::class, 'store']);
        Route::get('contratos/{contrato}/certificado-digital', [App\Http\Controllers\ContratoDocumentoController::class, 'certificateData']);
        Route::put('contratos/{contrato}/certificado-digital', [App\Http\Controllers\ContratoDocumentoController::class, 'saveCertificateData']);
        Route::delete('documentos-contrato/{documento}', [App\Http\Controllers\ContratoDocumentoController::class, 'destroy']);
        Route::post('cuotas/{cuota}/reenviar-factura', [App\Http\Controllers\CuotaController::class, 'reenviarFactura']);
        Route::get('cuotas/{cuota}/factura-preview-pdf', [App\Http\Controllers\CuotaController::class, 'previewFacturaPdf']);
        Route::post('cuotas/{cuota}/generar-factura', [App\Http\Controllers\CuotaController::class, 'generarFactura']);
        Route::post('cuotas/{cuota}/revertir-pago', [App\Http\Controllers\CuotaController::class, 'revertirPago']);
        Route::apiResource('cuotas', App\Http\Controllers\CuotaController::class)->only(['store', 'update', 'destroy']);
        Route::apiResource('avisos-saas', App\Http\Controllers\AvisoSaasController::class);
    });

});
