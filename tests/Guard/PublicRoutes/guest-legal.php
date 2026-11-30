<?php

declare(strict_types=1);

/*
| 公開の route の一覧（tests/Guard/RouteCoverageTest.php が合わせて見る）。機能の PR ごとにファイルを 1 つ足す。
| 1 行は [method（| でつなぐ）, uri, name]。
*/

return [
    ['GET|HEAD', 'g/legal', 'public.guest.legal'],
    ['GET|HEAD', 'g/privacy', 'public.guest.privacy'],
];
