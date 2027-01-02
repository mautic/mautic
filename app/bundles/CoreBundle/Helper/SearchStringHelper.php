<?php

namespace Mautic\CoreBundle\Helper;

final class SearchStringHelper
{
    public const COMMAND_NEGATE  = 0;

    public const COMMAND_POSIT   = 1;

    public const COMMAND_NEUTRAL = 2;

    private array $needsParsing = [
        ' ',
        '(',
        ')',
    ];

    private array $needsClosing = [
        'quote'       => '"',
        'parenthesis' => '(',
    ];

    private array $closingChars = [
        'quote'       => '"',
        'parenthesis' => ')',
    ];

    public function __construct(?array $needsParsing = null, ?array $needsClosing = null, ?array $closingChars = null)
    {
        if (null !== $needsParsing) {
            $this->needsParsing = $needsParsing;
        }

        if (null !== $needsClosing) {
            $this->needsClosing = $needsClosing;
        }

        if (null !== $closingChars) {
            $this->closingChars = $closingChars;
        }
    }

    /**
     * @param string $input
     */
    public static function parseSearchString($input, ?array $needsParsing = null, ?array $needsClosing = null, ?array $closingChars = null): \stdClass
    {
        $input = trim(strip_tags($input));

        $self = new self($needsParsing, $needsClosing, $closingChars);

        return $self->parseString($input);
    }

    public function parseString($input): \stdClass
    {
        return $this->splitUpSearchString($input);
    }

    public static function mergeCommands(&$filters, array $commands): void
    {
        if (!isset($filters->commands)) {
            $filters->commands = $commands;

            return;
        }

        foreach ($commands as $command => $status) {
            if (isset($filters->commands[$command])) {
                if ($status !== $filters->commands[$command]) {
                    $filters->commands[$command] = self::COMMAND_NEUTRAL;
                }
            } else {
                $filters->commands[$command] = $status;
            }
        }
    }

    private function addFilterCommand(&$filters, $mergeFilter): void
    {
        $command = $mergeFilter->command;
        if ('is' === $command) {
            // Special case
            $command = $command.':'.$mergeFilter->string;
        }
        if (!empty($command)) {
            if (!isset($filters->commands[$command])) {
                $filters->commands[$command] = ($mergeFilter->not) ? self::COMMAND_NEGATE : self::COMMAND_POSIT;
            } else {
                if (($mergeFilter->not && self::COMMAND_POSIT === $filters->commands[$command]) || !$mergeFilter->not && self::COMMAND_NEGATE === $filters->commands[$command]) {
                    $filters->commands[$command] = self::COMMAND_NEUTRAL;
                }
            }
        }
    }

    /**
     * @param string $input
     */
    private function splitUpSearchString($input, string $baseName = 'root', string $overrideCommand = ''): \stdClass
    {
        $keyCount                                 = 0;
        $command                                  = $overrideCommand;
        $filters                                  = new \stdClass();
        $filters->commands                        = [];
        $filters->{$baseName}                     = [];
        $filters->{$baseName}[$keyCount]          = new \stdClass();
        $filters->{$baseName}[$keyCount]->type    = 'and';
        $filters->{$baseName}[$keyCount]->command = $command;
        $filters->{$baseName}[$keyCount]->string  = '';
        $filters->{$baseName}[$keyCount]->not     = 0;
        $filters->{$baseName}[$keyCount]->strict  = 0;
        $chars                                    = str_split($input);
        $pos                                      = 0;
        $string                                   = '';
        $explicitCommandKeys = [];
        $commandValueKeys = [];

        // Iterate through every character to ensure that the search string is properly parsed from left to right while
        // considering quotes, parenthesis, and commands
        while (count($chars)) {
            $char = $chars[$pos];

            $string .= $char;
            unset($chars[$pos]);
            ++$pos;

            $isUrlScheme = ':' === $char && preg_match('/^[!+]?[!+]?[a-z][a-z0-9+.-]*:$/i', $string)
                && '/' === ($chars[$pos] ?? null) && '/' === ($chars[$pos + 1] ?? null);
            if (':' === $char && !isset($explicitCommandKeys[$keyCount])
                && !$isUrlScheme && !str_contains($string, '://')) {
                $explicitCommandKeys[$keyCount] = true;
                if ('' !== $overrideCommand) {
                    $filters->{$baseName}[$keyCount]->inheritedCommand = $overrideCommand;
                }
                // the string is a command
                $command = trim(substr($string, 0, -1));
                // Prefix modifiers belong to the term, not its literal name.
                // Preserve both exact-match and negation in either order.
                $modifierLength = strspn($command, '!+', 0, 2);
                $modifiers = substr($command, 0, $modifierLength);
                $command = substr($command, $modifierLength);
                if (str_contains($modifiers, '!')) {
                    $filters->{$baseName}[$keyCount]->not = 1;
                }
                if (str_contains($modifiers, '+')) {
                    $filters->{$baseName}[$keyCount]->strict = 1;
                }

                if ('' === $command) {
                    // No command precedes this colon: it belongs to the literal.
                    $command = $overrideCommand;
                    $filters->{$baseName}[$keyCount]->command = $command;
                    unset($filters->{$baseName}[$keyCount]->inheritedCommand);
                    $string = ':';
                    if ([] === $chars) {
                        $this->setFilter($filters, $baseName, $keyCount, $string, $command, $overrideCommand, true, null, false, false);
                    }
                    continue;
                }

                // Legacy bare unsupported prefixes are exact literals. The
                // single parenthesized literal case is marked separately below.
                $filters->{$baseName}[$keyCount]->literalFallbackStrict = true;
                $commandValueKeys[$keyCount] = true;

                if ([] === $chars) {
                    // Command hasn't been defined so don't allow empty or could end up searching entire table
                    $filters->{$baseName}[$keyCount]->command      = $command;
                    $filters->{$baseName}[$keyCount]->missingValue = true;
                    $this->addFilterCommand($filters, $filters->{$baseName}[$keyCount]);
                } else {
                    $filters->{$baseName}[$keyCount]->command = $command;
                    $string                                   = '';
                }
            } elseif (' ' === $char) {
                if (isset($explicitCommandKeys[$keyCount]) && '' === trim($string)
                    && preg_match('/^(?:(?:OR|AND)(?:\s|$)|(?i:[!+]{0,2}[a-z_][a-z0-9_-]*:)(?!\/\/))/', ltrim(implode('', $chars)))
                ) {
                    $inheritedType = $filters->{$baseName}[$keyCount]->type;
                    $filters->{$baseName}[$keyCount]->missingValue = true;
                    $this->addFilterCommand($filters, $filters->{$baseName}[$keyCount]);
                    // Finalize the empty command before an operator or next prefix;
                    // the next term gets its own command state and inherited scope.
                    $this->setFilter($filters, $baseName, $keyCount, $string, $command, $overrideCommand, false);
                    $filters->{$baseName}[$keyCount]->type = $inheritedType;
                }
                // arrived at the end of a single word that is not within a quote or parenthesis so add it as standalone
                if (' ' !== $string) {
                    $string = trim($string);
                    $type = !isset($explicitCommandKeys[$keyCount]) && in_array($string, ['OR', 'AND'], true) ? $string : '';
                    $this->setFilter($filters, $baseName, $keyCount, $string, $command, $overrideCommand, true, $type, [] !== $chars, !isset($explicitCommandKeys[$keyCount]), isset($commandValueKeys[$keyCount]));
                }
                continue;
            } elseif ($this->isGroupStart($char, $string)) {
                $string = ltrim($string);
                // arrived at a character that has a closing partner and thus needs to be parsed as a group

                // find the closing match
                $key = array_search($char, $this->needsClosing);

                $openingCount = 1;
                $closingCount = 1;

                // reiterate through the rest of the chars to find its closing match
                foreach ($chars as $k => $c) {
                    $string .= $c;
                    unset($chars[$k]);
                    ++$pos;

                    if ($c === $this->closingChars[$key] && $openingCount === $closingCount) {
                        // found the matching character (accounts for nesting)

                        // does group have a negative?
                        if (str_starts_with($string, '!')) {
                            $filters->{$baseName}[$keyCount]->not = 1;
                            $string                               = substr($string, 1);
                        }

                        // remove wrapping grouping chars
                        if (str_starts_with($string, $char) && substr($string, -1) === $c) {
                            $string = substr($string, 1, -1);
                        }

                        // handle characters that support nesting
                        $neededParsing = false;
                        if ('"' !== $c && '' !== trim($string)) {
                            // check to see if the nested string needs to be parsed as well
                            foreach (array_merge($this->needsParsing, '' === $command ? [':'] : []) as $parseMe) {
                                if (str_contains($string, $parseMe)) {
                                    $parsed = $this->splitUpSearchString($string, 'parsed', $command);
                                    if (':' === $parseMe) {
                                        // Keep the entire legacy literal fallback
                                        // even when a quote leaves a trailing tail.
                                        $filters->{$baseName}[$keyCount]->singleLiteralCommand = true;
                                        // This new recursion used to be a single
                                        // literal, so retain its substring mode.
                                        foreach ($parsed->parsed as $child) {
                                            if (isset($child->literalFallbackStrict)) {
                                                // Preserve the original value even
                                                // when empty, quoted or uppercase.
                                                $child->literalCommandValue = explode(':', $string, 2)[1] ?? '';
                                                $child->commandPrefixNot ??= $child->not;
                                                $child->commandPrefixStrict ??= $child->strict;
                                                $child->literalFallbackStrict = false;
                                            }
                                        }
                                    }
                                    $filters->{$baseName}[$keyCount]->children = $parsed->parsed;
                                    $neededParsing                             = true;
                                    break;
                                }
                            }
                        }

                        // A wrapper around only missing values is missing too;
                        // applying NOT must not turn invalid empty input into all rows.
                        $missingValue = $neededParsing
                            ? [] === array_filter($filters->{$baseName}[$keyCount]->children, static fn (\stdClass $child): bool => !($child->missingValue ?? false))
                            : '' !== $command && ('' === trim($string) || preg_match('/^"\s*"$/D', trim($string)));
                        if ($missingValue) {
                            $filters->{$baseName}[$keyCount]->missingValue = true;
                            $this->addFilterCommand($filters, $filters->{$baseName}[$keyCount]);
                        }
                        $negateLeaf = !$neededParsing && !$missingValue && '"' !== $c && !empty($filters->{$baseName}[$keyCount]->not);
                        if ($negateLeaf) {
                            // Flattening one term must retain the group's NOT
                            // separately from a NOT written inside that term.
                            $filters->{$baseName}[$keyCount]->not = 0;
                        }
                        $this->setFilter($filters, $baseName, $keyCount, $string, $command, $overrideCommand, !$neededParsing && !$missingValue, null, [] !== $chars, '"' !== $c, false, $negateLeaf);

                        break;
                    }
                    if ($c === $char) {
                        // this is another opening char so keep track of it to properly handle nested strings
                        ++$openingCount;
                    } elseif ($c === $this->closingChars[$key]) {
                        // this is a closing char within a nest but not the one to close the group
                        ++$closingCount;
                    }
                }
            } elseif ([] === $chars) {
                $filters->{$baseName}[$keyCount]->command = $command;
                $this->setFilter($filters, $baseName, $keyCount, $string, $command, $overrideCommand, true, null, false, !isset($explicitCommandKeys[$keyCount]), isset($commandValueKeys[$keyCount]));
            }// else keep concocting chars
        }

        if ($keyCount > 0 && isset($filters->{$baseName}[$keyCount])) {
            $last = $filters->{$baseName}[$keyCount];
            if ('' === ($last->string ?? null) && !isset($last->children)
                && !($last->missingValue ?? false) && !isset($explicitCommandKeys[$keyCount])) {
                // A next-term slot after trailing whitespace is not a predicate.
                unset($filters->{$baseName}[$keyCount]);
            }
        }

        return $filters;
    }

    private function setFilter(\stdClass &$filters, string &$baseName, int &$keyCount, string &$string, string &$command, string $overrideCommand,
        bool $setFilter = true,
        ?string $type = null,
        bool $setUpNext = true,
        bool $parseTermSyntax = true,
        bool $parseCommandValueModifiers = false,
        bool $negateLeaf = false): void
    {
        if (!empty($type)) {
            $filters->{$baseName}[$keyCount]->type = ('OR' === $type || 'AND' === $type) ? strtolower($type) : 'and';
        } elseif ($setFilter) {
            $string = trim($string);

            // remove operators and empty values
            if ('' === $string || ($parseTermSyntax && in_array($string, ['OR', 'AND'], true))) {
                if ($setUpNext) {
                    // keep the current filter so the next term has a filter to write to
                    $string = '';

                    return;
                }

                unset($filters->{$baseName}[$keyCount]);

                return;
            }

            // The repository owns the supported command vocabulary. A URL
            // remains literal unless its prefix is a supported command. Apply
            // this to an unquoted single group too, preserving explicit values.
            // A URL-like literal can end in a quoted fragment. The quote is
            // syntax for the outer parser, but it must not prevent a supported
            // URL scheme such as subject:// from retaining its field scope.
            if (($parseTermSyntax || '' === $command) && preg_match('/^[!+]{0,2}[a-z][a-z0-9+.-]*:\/\//i', $string)) {
                $filters->{$baseName}[$keyCount]->urlLikeLiteral = true;
            }

            // Convert search terms to lowercase, but only after checking for operators
            if (!empty($filters->{$baseName}[$keyCount]->command)) {
                $string = strtolower($string);
            }

            if (!isset($filters->{$baseName}[$keyCount]->strict)) {
                $filters->{$baseName}[$keyCount]->strict = 0;
            }
            if (!isset($filters->{$baseName}[$keyCount]->not)) {
                $filters->{$baseName}[$keyCount]->not = 0;
            }

            $modifierLength = in_array(substr($string, 0, 2), ['!+', '+!'], true) ? 2
                : ((str_starts_with($string, '+') || str_starts_with($string, '!')) ? 1 : 0);
            if ($parseCommandValueModifiers && $modifierLength > 0) {
                // Supported commands retain legacy unquoted value modifiers.
                // Keep the literal spelling and prefix flags for an unsupported
                // command, whose whole command:value belongs to literal search.
                $filters->{$baseName}[$keyCount]->literalCommandValue = $string;
                $filters->{$baseName}[$keyCount]->commandPrefixNot = $filters->{$baseName}[$keyCount]->not;
                $filters->{$baseName}[$keyCount]->commandPrefixStrict = $filters->{$baseName}[$keyCount]->strict;
            }
            if (($parseTermSyntax || $parseCommandValueModifiers) && $modifierLength > 0) {
                $modifiers = substr($string, 0, $modifierLength);
                if (str_contains($modifiers, '+')) {
                    $filters->{$baseName}[$keyCount]->strict = 1;
                }
                if (str_contains($modifiers, '!')) {
                    $filters->{$baseName}[$keyCount]->not = 1;
                }
                $string = substr($string, $modifierLength);
            }

            if ($negateLeaf) {
                $filters->{$baseName}[$keyCount]->not = (int) !$filters->{$baseName}[$keyCount]->not;
            }

            if ('' === $string && '' !== $command) {
                // A consumed modifier is a real, valueless predicate, not an
                // unused next-term slot that trailing-whitespace cleanup may drop.
                $filters->{$baseName}[$keyCount]->missingValue = true;
            }

            $filters->{$baseName}[$keyCount]->string = $string;

            $this->addFilterCommand($filters, $filters->{$baseName}[$keyCount]);
        }
        // A parsed group already has children, but still needs a fresh slot
        // for the next term. Operators only update that next slot's type.
        if ($setUpNext && empty($type)) {
            ++$keyCount;
            $filters->{$baseName}[$keyCount]          = new \stdClass();
            $filters->{$baseName}[$keyCount]->type    = 'and';
            $filters->{$baseName}[$keyCount]->command = $overrideCommand;
            $filters->{$baseName}[$keyCount]->string  = '';
            $filters->{$baseName}[$keyCount]->not     = 0;
            $filters->{$baseName}[$keyCount]->strict  = 0;
        }
        $string  = '';
        $command = $overrideCommand;
    }

    /**
     * Tells if a character opens a quote or a group. A parenthesis that follows other text, as in "Acme(Spain)",
     * belongs to that text. Only spaces and "!" may stand before the parenthesis of a group.
     */
    private function isGroupStart(string $char, string $textUpToChar): bool
    {
        return in_array($char, $this->needsClosing, true)
            && ('"' === $char || strspn($textUpToChar, ' !') === strlen($textUpToChar) - 1);
    }
}
