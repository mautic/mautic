<?php

declare(strict_types=1);

namespace Mautic\CoreBundle\Helper\Dsn;

final class Dsn implements \Stringable
{
    private const ALLOWED_DSN_ARRAY = [
        'sync://' => ['sync', ''],
    ];

    private ?string $encodedPath = null;

    /**
     * Create a new DSN.
     *
     * @param string                $scheme   The DSN scheme (e.g. sync://)
     * @param string                $host     The DSN host (e.g. localhost)
     * @param string|null           $user     The DSN user (e.g. root)
     * @param string|null           $password The DSN password (e.g. root)
     * @param int|null              $port     The DSN port (e.g. 3306)
     * @param string|null           $path     The decoded DSN path (e.g. bucket/name/two); use setEncodedPath() for encoded segments
     * @param array<string, string> $options  The DSN options (e.g. ['charset' => 'utf8'])
     */
    public function __construct(
        private string $scheme,
        private string $host,
        private ?string $user = null,
        private ?string $password = null,
        private ?int $port = null,
        private ?string $path = null,
        private array $options = [],
    ) {
    }

    /**
     * Convert from a DSN string to a DSN object.
     *
     * @param string $dsn The DSN string
     *
     * @return self The DSN object
     */
    public static function fromString(string $dsn): self
    {
        if (array_key_exists($dsn, self::ALLOWED_DSN_ARRAY)) {
            return new self(...self::ALLOWED_DSN_ARRAY[$dsn]);
        }

        if (false === $parsedDsn = parse_url($dsn)) {
            throw new \InvalidArgumentException(sprintf('The "%s" DSN is invalid.', $dsn));
        }

        if (!isset($parsedDsn['scheme'])) {
            throw new \InvalidArgumentException(sprintf('The "%s" DSN must contain a scheme.', $dsn));
        }

        if (!isset($parsedDsn['host'])) {
            throw new \InvalidArgumentException(sprintf('The "%s" DSN must contain a host (use "default" by default).', $dsn));
        }

        $host     = urldecode($parsedDsn['host']);
        $user     = '' !== ($parsedDsn['user'] ?? '') ? rawurldecode($parsedDsn['user']) : null;
        $password = '' !== ($parsedDsn['pass'] ?? '') ? rawurldecode($parsedDsn['pass']) : null;
        $port     = $parsedDsn['port'] ?? null;
        parse_str($parsedDsn['query'] ?? '', $query);

        // Remove only the separator after the authority, so a path that starts with "/" survives a parse and a rebuild.
        $path = isset($parsedDsn['path']) ? preg_replace('#^/#', '', $parsedDsn['path']) : null;

        return (new self($parsedDsn['scheme'], $host, $user, $password, $port, null, $query))
            ->setEncodedPath($path);
    }

    public function __toString(): string
    {
        $dsn = $this->scheme.'://';

        if (null !== $this->user) {
            $dsn .= rawurlencode($this->user);
        }

        if (null !== $this->password) {
            $dsn .= ':'.rawurlencode($this->password);
        }

        if (null !== $this->user || null !== $this->password) {
            $dsn .= '@';
        }

        $dsn .= urlencode($this->host);

        if ($this->port) {
            $dsn .= ':'.$this->port;
        }

        $path = $this->getEncodedPath();
        if (null !== $path && '' !== $path) {
            $dsn .= '/'.(null !== $this->encodedPath ? $this->encodePath($path) : $path);
        }

        $query = http_build_query($this->options);

        if ($query) {
            $dsn .= '?'.$query;
        }

        return $dsn;
    }

    /**
     * Percent-encode each path segment on its own, so that "/" keeps separating segments and a segment that is
     * already encoded (for example "%2f") is kept rather than encoded a second time.
     * Preserve literal "+" separately from "%2B": transports may decode the former as a space.
     */
    private function encodePath(string $path): string
    {
        return implode('/', array_map(
            static fn (string $segment): string => implode('+', array_map(
                static fn (string $part): string => rawurlencode(rawurldecode($part)),
                explode('+', $segment)
            )),
            explode('/', $path)
        ));
    }

    public function getScheme(): string
    {
        return $this->scheme;
    }

    public function setScheme(string $scheme): self
    {
        $dsn         = clone $this;
        $dsn->scheme = $scheme;

        return $dsn;
    }

    public function getHost(): string
    {
        return $this->host;
    }

    public function setHost(string $host): self
    {
        $dsn       = clone $this;
        $dsn->host = $host;

        return $dsn;
    }

    public function getUser(): ?string
    {
        return $this->user;
    }

    public function setUser(?string $user): self
    {
        $dsn       = clone $this;
        $dsn->user = $user;

        return $dsn;
    }

    public function getPassword(): ?string
    {
        return $this->password;
    }

    public function setPassword(?string $password): self
    {
        $dsn           = clone $this;
        $dsn->password = $password;

        return $dsn;
    }

    public function getPort(): ?int
    {
        return $this->port;
    }

    public function setPort(?int $port): self
    {
        $dsn       = clone $this;
        $dsn->port = $port;

        return $dsn;
    }

    public function getOption(string $key): ?string
    {
        return $this->options[$key] ?? null;
    }

    /**
     * @return array<string, string>
     */
    public function getOptions(): array
    {
        return $this->options;
    }

    /**
     * @param array<string, string> $options
     */
    public function setOptions(array $options): self
    {
        $dsn          = clone $this;
        $dsn->options = $options;

        return $dsn;
    }

    public function getPath(): ?string
    {
        return $this->path;
    }

    public function setPath(?string $path): self
    {
        $dsn              = clone $this;
        $dsn->path        = $path;
        $dsn->encodedPath = null;

        return $dsn;
    }

    /**
     * Return the encoded path without the leading URI separator, preserving segment boundaries.
     *
     * A path given to setEncodedPath() is returned exactly as it was set. Only __toString() encodes its segments,
     * so cast the DSN to a string rather than putting this value into a DSN yourself.
     */
    public function getEncodedPath(): ?string
    {
        return $this->encodedPath ?? (null !== $this->path ? urlencode($this->path) : null);
    }

    /**
     * Set a path containing encoded segments, such as "%2f/emails". Literal slashes separate segments.
     */
    public function setEncodedPath(?string $path): self
    {
        $dsn              = clone $this;
        $dsn->encodedPath = $path;
        // Preserve the historical decoded and trimmed getPath() representation for existing callers.
        $dsn->path = null !== $path ? ltrim(urldecode($path), '/') : null;

        return $dsn;
    }
}
