<?php

declare(strict_types=1);

$redirectBody = str_repeat('x', 60_000);

if (!isset($_GET['isRedirected'])) {
    header('Location: /redirect-to-text.php?isRedirected=1', true, 302);
    echo $redirectBody;

    return;
}

header('Content-Type: text/plain');
echo str_repeat('x', 65_536 - strlen($redirectBody)).str_repeat("\x01", 100_000);
