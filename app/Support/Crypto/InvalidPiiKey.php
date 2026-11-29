<?php

declare(strict_types=1);

namespace App\Support\Crypto;

use RuntimeException;

/**
 * PII の鍵が使えない形のときに投げる。
 * メッセージは env のキー名と理由だけ。鍵の値は載せない。
 */
final class InvalidPiiKey extends RuntimeException {}
