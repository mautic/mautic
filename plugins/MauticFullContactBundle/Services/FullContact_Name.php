<?php

declare(strict_types=1);

namespace MauticPlugin\MauticFullContactBundle\Services;

/**
 * This class handles everything related to names that aren't person-based info lookup.
 *
 * @author   Keith Casey <contrib@caseysoftware.com>
 * @license  http://www.apache.org/licenses/LICENSE-2.0 Apache
 */
final class FullContact_Name extends FullContact_Base
{
    /**
     * Supported lookup methods.
     */
    protected array $_supportedMethods = ['normalizer', 'deducer', 'similarity', 'stats', 'parser'];

    protected string $_resourceUri      = '';

    /**
     * This takes a name and breaks it into its individual parts.
     *
     * @param string $name
     * @param string $casing -> valid values are uppercase, lowercase, titlecase
     */
    public function normalizer($name, string $casing = 'titlecase'): ?\stdClass
    {
        $this->_resourceUri = '/name/normalizer.json';
        $this->_execute(['q' => $name, 'method' => 'normalizer', 'casing' => $casing]);

        return $this->response_obj;
    }

    /**
     * This resolves a person's name from either their email address or a
     *   username. This is basically a wrapper for the Person lookup methods.
     *
     * @param string $type   -> valid values are email and username
     * @param string $casing -> valid values are uppercase, lowercase, titlecase
     */
    public function deducer(string $value, string $type = 'email', string $casing = 'titlecase'): ?\stdClass
    {
        $this->_resourceUri = '/name/deducer.json';
        $this->_execute([$type => $value, 'method' => 'deducer', 'casing' => $casing]);

        return $this->response_obj;
    }

    /**
     * These are two names to compare.
     *
     * @param string $name1
     * @param string $name2
     */
    public function similarity($name1, $name2, string $casing = 'titlecase'): ?\stdClass
    {
        $this->_resourceUri = '/name/similarity.json';
        $this->_execute(['q1' => $name1, 'q2' => $name2, 'method' => 'similarity', 'casing' => $casing]);

        return $this->response_obj;
    }

    public function stats(string $value, string $type = 'givenName', string $casing = 'titlecase'): ?\stdClass
    {
        $this->_resourceUri = '/name/stats.json';
        $this->_execute([$type => $value, 'method' => 'stats', 'casing' => $casing]);

        return $this->response_obj;
    }

    public function parser(string $name, string $casing = 'titlecase'): ?\stdClass
    {
        $this->_resourceUri = '/name/parser.json';
        $this->_execute(['q' => $name, 'method' => 'parser', 'casing' => $casing]);

        return $this->response_obj;
    }
}
