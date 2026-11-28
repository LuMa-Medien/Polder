<?php

declare(strict_types=1);

// Nur für PHPStan: Konstanten aus tests/bootstrap.php bekannt machen (Typen über dynamicConstantNames).
if (!defined('POLDER_TEST_TMP')) {
    define('POLDER_TEST_TMP', sys_get_temp_dir());
}
if (!defined('POLDER_TEST_ENV')) {
    define('POLDER_TEST_ENV', ['APP_ENV' => 'test']);
}
