<?php

// PHPUnit bootstrap: autoloading only. The suite runs without a database,
// a MODX install or a network — the fakes in Tests\Support stand in for all
// three. The fake install of the harnesses is https://social.mysite.tld
// (never a placeholder host; the placeholder guard would reject it).
require __DIR__ . '/../vendor/autoload.php';

// deterministic clock formatting across the harnesses' environments
date_default_timezone_set('UTC');
