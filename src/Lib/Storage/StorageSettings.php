<?php
declare(strict_types=1);

namespace App\Lib\Storage;

use SensitiveParameter;

/**
 * Storage connection of one company.
 */
final readonly class StorageSettings
{
    /**
     * HTTPS address without a trailing slash. Dropbox has no address of its own.
     */
    public string $url;

    /**
     * @param string $account Service account, application ID or Dropbox app key.
     * @param string $password Password, application secret or Dropbox refresh token.
     * @param string $tenant Microsoft Entra tenant or the Dropbox namespace that holds the files.
     * @param string $root Company folder. The last part can be a template for year folders, such as `_p{{year}}`.
     */
    public function __construct(
        public string $provider,
        string $url,
        public string $account,
        #[SensitiveParameter]
        public string $password,
        public string $tenant = '',
        public string $root = '',
    ) {
        $url = rtrim(trim($url), '/');
        // Accept a bare hostname with an optional port. Never downgrade to HTTP.
        $this->url = preg_match('/^[a-z0-9.-]+(?::[0-9]+)?$/iD', $url) ? 'https://' . $url : $url;
    }

    /**
     * Require an HTTPS address without credentials or parameters, and a complete service account.
     */
    public function valid(): bool
    {
        return filter_var($this->url, FILTER_VALIDATE_URL) && str_starts_with($this->url, 'https://') &&
            !array_intersect(['user', 'pass', 'query', 'fragment'], array_keys((array)parse_url($this->url))) &&
            $this->account !== '' && $this->password !== '';
    }

    /**
     * Identify the server for stored project locations. This also works without a password.
     */
    public function server(): string
    {
        return StorageProvider::server($this);
    }

    /**
     * Distinct servers can hold unrelated folders and accounts with the same name.
     */
    public function serverKey(): string
    {
        return hash('sha256', mb_strtolower($this->server()));
    }

    /**
     * Use a saved password or another folder with the same connection.
     */
    public function with(
        #[SensitiveParameter]
        string $password,
        ?string $root = null,
    ): self {
        return new self($this->provider, $this->url, $this->account, $password, $this->tenant, $root ?? $this->root);
    }

    /**
     * A saved password works only for the connection it was entered for.
     */
    public function sameConnection(self $other): bool
    {
        return [$this->provider, $this->url, $this->account, $this->tenant] ===
            [$other->provider, $other->url, $other->account, $other->tenant];
    }

    /**
     * Keep the password out of debug pages and logs.
     *
     * @return array<string, string>
     */
    public function __debugInfo(): array
    {
        return ['password' => '***'] + get_object_vars($this);
    }
}
