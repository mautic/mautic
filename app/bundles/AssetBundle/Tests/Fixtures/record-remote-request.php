<?php

declare(strict_types=1);

file_put_contents('php://stderr', sprintf("Request: %s %s\n", $_SERVER['REQUEST_METHOD'], $_SERVER['REQUEST_URI']));

return false;
