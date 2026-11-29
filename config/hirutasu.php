<?php

declare(strict_types=1);

return [

    /*
    | PII（呼び名・オーナーの氏名と電話）の暗号と、トークンのハッシュの鍵。
    | どちらも base64 の 32 byte。APP_KEY とも、互いとも別の値にする。
    | 鍵は App\Support\Crypto\PiiKeys が確かめる。
    */
    'pii' => [
        'encryption_key' => env('PII_ENCRYPTION_KEY'),
        'index_key' => env('PII_INDEX_KEY'),
    ],

    /*
    | 公開の後なら true、公開の前なら false（設計書 §9-10）。
    | 生の値のまま持つ（未設定は null）。本番の起動で bool かを確かめる。
    */
    'launched' => env('HIRUTASU_LAUNCHED'),

];
