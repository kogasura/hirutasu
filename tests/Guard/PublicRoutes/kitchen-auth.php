<?php

declare(strict_types=1);

/*
| 公開の route の一覧（tests/Guard/RouteCoverageTest.php が合わせて見る）。機能の PR ごとにファイルを 1 つ足す。
| 1 行は [method（| でつなぐ）, uri, name]。
| 店のオーナーの入口（routes/public/kitchen-auth.php）。ログアウト（kitchen.logout）はオーナーの組なので、ここに書かない。
*/

return [
    ['GET|HEAD', 'kitchen/login', 'public.kitchen.login'],
    ['POST', 'kitchen/login', 'public.kitchen.login.store'],
    ['GET|HEAD', 'kitchen/login/code', 'public.kitchen.login.code'],
    ['POST', 'kitchen/login/code', 'public.kitchen.login.code.store'],
    ['POST', 'kitchen/login/code/resend', 'public.kitchen.login.code.resend'],
    ['POST', 'kitchen/login/code/cancel', 'public.kitchen.login.code.cancel'],
    ['GET|HEAD', 'kitchen/forgot', 'public.kitchen.forgot'],
    ['POST', 'kitchen/forgot', 'public.kitchen.forgot.store'],
    ['GET|HEAD', 'kitchen/reset', 'public.kitchen.reset'],
    ['POST', 'kitchen/reset/check', 'public.kitchen.reset.check'],
    ['POST', 'kitchen/reset', 'public.kitchen.reset.store'],
];
