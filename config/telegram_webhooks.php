<?php

/*
|--------------------------------------------------------------------------
| Telegram webhook watchdog
|--------------------------------------------------------------------------
| `telegram:webhook-watch` komandasi har bir bot uchun getWebhookInfo
| qiladi va URL bo'sh yoki boshqa bo'lib qolsa, shu yerdagi URL ga
| qaytadan setWebhook qiladi. Yangi bot qo'shsangiz shu ro'yxatga qo'shing.
*/

return [

    'bots' => [
        'logistic_group_bot' => [
            'token' => env('TELEGRAM_TRANCEKA_BOT_TOKEN'),
            'url'   => 'https://webhook.izicrm.uz/api/telegram/tranceka-webhook',
        ],
        'E_Ombor_Bot' => [
            'token' => env('TELEGRAM_E_OMBOR_BOT_TOKEN'),
            'url'   => 'https://webhook.izicrm.uz/api/telegram-webhook',
        ],
        'egs_davomat_bot' => [
            'token' => env('TELEGRAM_DAVOMAT_BOT_TOKEN'),
            'url'   => 'https://webhook.izicrm.uz/api/telegram/davomat-webhook',
            'secret' => env('TELEGRAM_DAVOMAT_BOT_SECRET'),
            'allowed_updates' => ['message'],
        ],
        'egs_zadolzhennost_bot' => [
            'token' => env('TELEGRAM_BOT_TOKEN3'),
            'url'   => 'https://webhook.izicrm.uz/api/telegram/debt-webhook',
        ],
        'EGS_phone_number_bot' => [
            'token' => env('TELEGRAM_CONTACT_BOT_TOKEN'),
            'url'   => 'https://webhook.izicrm.uz/api/telegram/contact-webhook',
        ],
        'egs_materialniy_otchet_bot' => [
            'token' => env('TELEGRAM_MATERIAL_REQUEST_BOT_TOKEN'),
            'url'   => 'https://webhook.izicrm.uz/api/telegram/material-request-webhook',
        ],
        'Kanal_13_Admin_Bot' => [
            'token' => env('TELEGRAM_TARIFF_BOT_TOKEN'),
            'url'   => 'https://webhook.izicrm.uz/api/tariff-webhook',
        ],
        'contact_asst_bot' => [
            'token' => env('TELEGRAM_CONTACT_AS_BOT_TOKEN'),
            'url'   => 'https://webhook.izicrm.uz/api/telegram/webhook',
        ],
        'MyFinEGSbot' => [
            'token' => env('TELEGRAM_MYFIN_EGS_BOT_TOKEN'),
            'url'   => 'https://webhook.izicrm.uz/api/telegram/myfin-egs-webhook',
        ],
        'MyFinExpressBot' => [
            'token' => env('TELEGRAM_MYFIN_EXPRESS_BOT_TOKEN'),
            'url'   => 'https://webhook.izicrm.uz/api/telegram/myfin-express-webhook',
        ],
        'eastline_express_bot' => [
            'token' => env('TELEGRAM_EXPRESS_BOT_TOKEN'),
            'url'   => 'https://webhook.izicrm.uz/api/telegram/express-webhook',
        ],
        'izicrm_hh_bot' => [
            'token' => env('TELEGRAM_HH_BOT_TOKEN'),
            'url'   => 'https://webhook.izicrm.uz/api/telegram/hh-webhook',
            // Telegram har so'rovda X-Telegram-Bot-Api-Secret-Token sarlavhasida qaytaradi
            'secret' => env('TELEGRAM_HH_BOT_SECRET'),
            'allowed_updates' => ['message', 'callback_query', 'my_chat_member'],
        ],
        'hujjat_pdf_bot' => [
            'token' => env('TELEGRAM_HUJJAT_PDF_BOT_TOKEN'),
            'url'   => 'https://webhook.izicrm.uz/api/telegram/hujjat-pdf-webhook',
            'secret' => env('TELEGRAM_HUJJAT_PDF_BOT_SECRET'),
            'allowed_updates' => ['message'],
        ],
    ],

];
