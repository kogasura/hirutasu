<?php

declare(strict_types=1);

use Tests\TestCase;

/*
| Feature のテストは Laravel のアプリを起こす TestCase の上で走らせる。
| Unit のテストは素の PHPUnit の TestCase のまま（アプリを起こさない）。
*/
pest()->extend(TestCase::class)->in('Feature');
