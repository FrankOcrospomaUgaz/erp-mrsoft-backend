<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Third Party Services
    |--------------------------------------------------------------------------
    |
    | This file is for storing the credentials for third party services such
    | as Mailgun, Postmark, AWS and more. This file provides the de facto
    | location for this type of information, allowing packages to have
    | a conventional file to locate the various service credentials.
    |
    */

    'mailgun' => [
        'domain' => env('MAILGUN_DOMAIN'),
        'secret' => env('MAILGUN_SECRET'),
        'endpoint' => env('MAILGUN_ENDPOINT', 'api.mailgun.net'),
        'scheme' => 'https',
    ],

    'postmark' => [
        'token' => env('POSTMARK_TOKEN'),
    ],

    'hotelhub' => [
        'base_url' => env('HOTELHUB_BASE_URL'),
        'integration_secret' => env('HOTELHUB_INTEGRATION_SECRET'),
    ],

    'ses' => [
        'key' => env('AWS_ACCESS_KEY_ID'),
        'secret' => env('AWS_SECRET_ACCESS_KEY'),
        'region' => env('AWS_DEFAULT_REGION', 'us-east-1'),
    ],

    'ruc_lookup' => [
        'url' => env('RUC_LOOKUP_URL'),
        'token' => env('RUC_LOOKUP_TOKEN'),
        'token_header' => env('RUC_LOOKUP_TOKEN_HEADER', 'Authorization'),
        'token_prefix' => env('RUC_LOOKUP_TOKEN_PREFIX', 'Bearer'),
        'timeout' => env('RUC_LOOKUP_TIMEOUT', 10),
    ],

    'whatsapp' => [
        'token' => env('META_AUTH_TOKEN'),
        'phone_number_id' => env('META_WHATSAPP_PHONE_NUMBER_ID', '202127742990342'),
        'version' => env('META_WHATSAPP_API_VERSION', 'v19.0'),
        'base_url' => env('META_WHATSAPP_API_BASE', 'https://graph.facebook.com'),
        'template_name' => env('META_WHATSAPP_TEMPLATE', 'hotelhub_pdf_invoice'),
    ],

    'kuti' => [
        'base_url' => env('KUTI_BASE_URL', 'https://api.kuti.pe/v1'),
        'secret_key' => env('KUTI_SECRET_KEY'),
        'webhook_secret' => env('KUTI_WEBHOOK_SECRET'),
        'success_url' => env('KUTI_SUCCESS_URL'),
        'timeout' => env('KUTI_TIMEOUT', 20),
        'charge_time' => env('KUTI_CHARGE_TIME', '09:00'),
    ],

    'email_api' => [
        'endpoint' => env('COMPROBANTES_MAIL_ENDPOINT', env('EMAIL_API_ENDPOINT', 'https://facturae-garzasoft.com/facturacion/enviaEmail/envia_correo_json.php')),
        'token' => env('COMPROBANTES_MAIL_TOKEN', env('EMAIL_API_TOKEN')),
        'timeout' => env('EMAIL_API_TIMEOUT', 20),
        // El frontend vive en Vercel; APP_URL apunta al backend y no debe usarse
        // para enlaces que se envian por correo.
        'frontend_url' => rtrim(env('CLIENT_APP_URL', 'https://erp-garzasoft.vercel.app'), '/'),
    ],

];
