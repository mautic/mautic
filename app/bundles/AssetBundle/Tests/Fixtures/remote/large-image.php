<?php

declare(strict_types=1);

header('Content-Type: image/jpeg');
readfile(__DIR__.'/image.jpg');
echo str_repeat("\0", 1_000_000);
