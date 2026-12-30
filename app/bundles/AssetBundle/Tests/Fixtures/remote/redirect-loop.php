<?php

declare(strict_types=1);

usleep((int) $_GET['milliseconds'] * 1000);
header('Location: '.$_SERVER['REQUEST_URI'], true, 302);
echo str_repeat('x', (int) $_GET['bytes']);
