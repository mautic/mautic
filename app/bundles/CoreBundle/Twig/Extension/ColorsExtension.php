<?php

declare(strict_types=1);

namespace Mautic\CoreBundle\Twig\Extension;

final class ColorsExtension
{
    /**
     * Returns 'black' or 'white' depending on which provides better contrast against the given color.
     *
     * @param string $hexColor Color in hex format (with or without #)
     */
    #[\Twig\Attribute\AsTwigFunction(name: 'contrast_color', isSafe: ['html'])]
    public function getContrastColor(string $hexColor): string
    {
        $hexColor = ltrim($hexColor, '#');

        if (3 === strlen($hexColor)) {
            $hexColor = str_repeat($hexColor[0], 2).str_repeat($hexColor[1], 2).str_repeat($hexColor[2], 2);
        }

        if (!preg_match('/^[0-9A-Fa-f]{6}$/', $hexColor)) {
            return 'black';
        }

        $red   = $this->linearizeChannel(substr($hexColor, 0, 2));
        $green = $this->linearizeChannel(substr($hexColor, 2, 2));
        $blue  = $this->linearizeChannel(substr($hexColor, 4, 2));

        $luminance     = 0.2126 * $red + 0.7152 * $green + 0.0722 * $blue;
        $blackContrast = ($luminance + 0.05) / 0.05;
        $whiteContrast = 1.05 / ($luminance + 0.05);

        return $blackContrast >= $whiteContrast ? 'black' : 'white';
    }

    private function linearizeChannel(string $hexChannel): float
    {
        $channel = hexdec($hexChannel) / 255;

        return $channel <= 0.04045 ? $channel / 12.92 : (($channel + 0.055) / 1.055) ** 2.4;
    }
}
