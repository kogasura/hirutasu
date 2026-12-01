<?php

declare(strict_types=1);

/*
| 公開の route の一覧（tests/Guard/RouteCoverageTest.php が合わせて見る）。機能の PR ごとにファイルを 1 つ足す。
| 1 行は [method（| でつなぐ）, uri, name]。
| 前の URL（g/legal・g/privacy）は 301 で新しい URL へ送るだけの route。
*/

return [
    ['GET|HEAD', 'legal', 'public.guest.legal'],
    ['GET|HEAD', 'privacy', 'public.guest.privacy'],
    ['GET|HEAD', 'g/legal', 'public.guest.legal.moved'],
    ['GET|HEAD', 'g/privacy', 'public.guest.privacy.moved'],
];
