<?php

namespace Mautic\LeadBundle\Helper;

use Mautic\CoreBundle\Helper\DateTimeHelper;
use Mautic\CoreBundle\Helper\ParamsLoaderHelper;
use Mautic\LeadBundle\Entity\LeadRepository;

final class TokenHelper
{
    /**
     * What may follow the "|" in a contact token to format its value, instead of a default value.
     */
    private const array VALUE_MODIFIERS = ['true', 'date', 'time', 'datetime', 'label'];

    public const string REGEX = '/({|%7B)(contact|company)field=(.*?)(}|%7D)/';

    private const string DATETIME_REGEX = '/({|%7B)datetime=(.*?)(}|%7D)/';

    private static ?array $parameters = null;

    /**
     * @param string $content
     * @param bool   $replace If true, search/replace will be executed on $content and the modified $content returned
     *                        rather than an array of found matches
     *
     * @return array|string
     */
    public static function findLeadTokens($content, array|null $lead, bool $replace = false)
    {
        if (!$lead) {
            return $replace ? $content : [];
        }

        // Search for bracket or bracket encoded
        $tokenList        = [];
        $foundMatches     = preg_match_all(self::REGEX, $content, $matches);
        $foundDateMatches = preg_match_all(self::DATETIME_REGEX, $content, $dateMatches);

        if ($foundMatches || $foundDateMatches) {
            foreach ($matches[3] as $key => $match) {
                $token = $matches[0][$key];

                if (isset($tokenList[$token])) {
                    continue;
                }

                $alias             = self::getFieldAlias($match);
                $defaultValue      = self::getTokenDefaultValue($match);
                $tokenList[$token] = self::getTokenValue($lead, $alias, $defaultValue);
            }

            foreach ($dateMatches[2] as $key => $match) {
                $token = $dateMatches[0][$key];

                if (isset($tokenList[$token])) {
                    continue;
                }

                $dt                = new DateTimeHelper($match);
                $tokenList[$token] = $dt->toLocalString(DateTimeHelper::FORMAT_DB);
            }

            if ($replace) {
                $content = str_replace(array_keys($tokenList), $tokenList, $content);
            }
        }

        return $replace ? $content : $tokenList;
    }

    /**
     * The contact tokens in the content with their default values, for a message that has no contact
     * behind it, such as a copy of an email forwarded to somebody else.
     *
     * @return array<string, string>
     */
    public static function findLeadTokenDefaults(string $content): array
    {
        $tokenList = [];
        if (!preg_match_all(self::REGEX, $content, $matches)) {
            return $tokenList;
        }

        foreach ($matches[3] as $key => $match) {
            $defaultValue = self::getTokenDefaultValue($match);
            // A modifier says how to format the value, it is not a text to show instead of it
            $tokenList[$matches[0][$key]] = in_array($defaultValue, self::VALUE_MODIFIERS, true) ? '' : $defaultValue;
        }

        return $tokenList;
    }

    public static function validToken(string $content): bool
    {
        return (bool) preg_match(self::REGEX, $content);
    }

    public static function getTokenFieldAlias(string $content): string
    {
        $foundMatches = preg_match(self::REGEX, $content, $matches);

        return $foundMatches ? self::getFieldAlias($matches[3]) : '';
    }

    /**
     * Returns correct token value from provided list of tokens and the concrete token.
     *
     * @param array<string, mixed> $tokens like ['{contactfield=website}' => 'https://mautic.org']
     * @param string               $token  like '{contactfield=website|https://default.url}'
     *
     * @return string empty string if no match
     */
    public static function getValueFromTokens(array $tokens, $token)
    {
        $token   = str_replace(['{', '}'], '', $token);
        $alias   = self::getFieldAlias($token);
        $default = self::getTokenDefaultValue($token);

        return empty($tokens["{{$alias}}"]) ? $default : $tokens["{{$alias}}"];
    }

    /**
     * @param array<string, mixed> $lead
     *
     * @return mixed
     */
    private static function getTokenValue(array $lead, string $alias, string $defaultValue)
    {
        $value = '';
        if (isset($lead[$alias])) {
            $value = $lead[$alias];
        } elseif (!empty($lead['companies'])) {
            foreach ($lead['companies'] as $company) {
                if (isset($company['is_primary'], $company[$alias]) && 1 === (int) $company['is_primary']) {
                    $value = $company[$alias];
                    break;
                }
            }
        }
        if ('' !== $value) {
            switch ($defaultValue) {
                case 'label':
                    $value = self::getNormalizeValue($alias, $value);
                    break;
                case 'true':
                    $value = urlencode($value);
                    break;
                case 'datetime':
                case 'date':
                case 'time':
                    $dt   = new DateTimeHelper($value);
                    $date = $dt->getDateTime()->format(
                        self::getParameter('date_format_dateonly')
                    );
                    $time = $dt->getDateTime()->format(
                        self::getParameter('date_format_timeonly')
                    );
                    switch ($defaultValue) {
                        case 'datetime':
                            $value = $date.' '.$time;
                            break;
                        case 'date':
                            $value = $date;
                            break;
                        case 'time':
                            $value = $time;
                            break;
                    }
                    break;
            }
        }
        if (in_array($defaultValue, self::VALUE_MODIFIERS, true)) {
            return $value;
        }

        return '' !== $value ? $value : $defaultValue;
    }

    private static function getTokenDefaultValue(string $match): string
    {
        $fallbackCheck = explode('|', $match);
        if (!isset($fallbackCheck[1])) {
            return '';
        }

        return $fallbackCheck[1];
    }

    private static function getFieldAlias(string $match): string
    {
        $fallbackCheck = explode('|', $match);

        return $fallbackCheck[0];
    }

    /**
     * @return mixed
     */
    private static function getParameter(string $parameter)
    {
        if ([] === self::$parameters) {
            self::$parameters = new ParamsLoaderHelper()->getParameters();
        }

        return self::$parameters[$parameter];
    }

    /**
     * @param mixed[]|string|int|float|bool $value
     *
     * @return mixed|string
     */
    private static function getNormalizeValue(string $alias, array|string|int|float|bool $value)
    {
        $field = array_merge(LeadRepository::getLeadFieldRepository()->getFields()[$alias], ['value' => $value]);

        return CustomFieldValueHelper::normalizeValue($field);
    }
}
