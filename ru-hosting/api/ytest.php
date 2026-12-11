<?php
/**
 * Временная диагностика Яндекс API с российского хостинга.
 * Удаляется сразу после проверки. Токен обязателен.
 */
header('Content-Type: application/json; charset=utf-8');

$token = 'klm-diag-20261211-7f3c9a';
if (($_GET['token'] ?? '') !== $token) {
    http_response_code(403);
    echo json_encode(['error' => 'forbidden'], JSON_UNESCAPED_UNICODE);
    exit;
}

function request_url(string $url, string $referer): array
{
    $ch = curl_init($url);
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT => 20,
        CURLOPT_CONNECTTIMEOUT => 10,
        CURLOPT_FOLLOWLOCATION => false,
        CURLOPT_SSL_VERIFYPEER => false,
        CURLOPT_SSL_VERIFYHOST => false,
        CURLOPT_HTTPHEADER => [
            'Accept: application/json,text/javascript,*/*',
            'Referer: ' . $referer,
            'User-Agent: Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 Chrome/131 Safari/537.36',
        ],
    ]);
    $body = curl_exec($ch);
    $code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $error = curl_error($ch);
    curl_close($ch);

    return [
        'http' => $code,
        'body' => is_string($body) ? mb_substr($body, 0, 700) : '',
        'error' => $error,
    ];
}

$jsKey = '94bc240b-3202-410b-997c-1ed7bb07e42b';
$geoKey = '8d4d6b68-fe31-4636-b48c-94d46328c700';
$address = 'Москва, 2-я улица Энтузиастов, 5к10';

$out = [
    'server' => $_SERVER['SERVER_ADDR'] ?? '',
    'remote' => $_SERVER['REMOTE_ADDR'] ?? '',
    'checks' => [
        'js_kalerm_ru' => request_url(
            'https://api-maps.yandex.ru/v3/?apikey=' . rawurlencode($jsKey) . '&lang=ru_RU',
            'https://kalerm.ru/'
        ),
        'js_pages_dev' => request_url(
            'https://api-maps.yandex.ru/v3/?apikey=' . rawurlencode($jsKey) . '&lang=ru_RU',
            'https://kalerm.pages.dev/'
        ),
        'geocoder_v1_geo_key' => request_url(
            'https://geocode-maps.yandex.ru/v1/?apikey=' . rawurlencode($geoKey)
                . '&geocode=' . rawurlencode($address) . '&format=json&lang=ru_RU',
            'https://kalerm.ru/'
        ),
        'geocoder_1x_geo_key' => request_url(
            'https://geocode-maps.yandex.ru/1.x/?apikey=' . rawurlencode($geoKey)
                . '&geocode=' . rawurlencode($address) . '&format=json&lang=ru_RU',
            'https://kalerm.ru/'
        ),
        'geocoder_v1_js_key' => request_url(
            'https://geocode-maps.yandex.ru/v1/?apikey=' . rawurlencode($jsKey)
                . '&geocode=' . rawurlencode($address) . '&format=json&lang=ru_RU',
            'https://kalerm.ru/'
        ),
    ],
];

echo json_encode($out, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT);
