<?php

declare(strict_types=1);

it('トップの画面が 200 を返す', function (): void {
    $this->get('/')->assertStatus(200);
});
