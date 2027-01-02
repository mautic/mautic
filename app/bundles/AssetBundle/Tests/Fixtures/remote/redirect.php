<?php

declare(strict_types=1);

header('Location: http://localhost:'.$_SERVER['SERVER_PORT'].'/image.jpg', true, 302);
header('Content-Length: 5');
echo 'Moved';
