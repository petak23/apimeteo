<?php
declare(strict_types=1);

require __DIR__ . '/../vendor/autoload.php';

use Tester\Environment;

Environment::setup();

// DI kontajner aplikácie – z neho sa v testoch získavajú služby (modely a pod.)
return App\Bootstrap::boot()->createContainer();
