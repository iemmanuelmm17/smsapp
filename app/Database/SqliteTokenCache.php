<?php
declare(strict_types=1);

namespace SmsApp\Database;

use PDO;
use SmsApp\NetSapiens\DTO\TokenData;
use SmsApp\NetSapiens\TokenCacheInterface;
use SmsApp\Support\Crypto;
use Throwable;

final class SqliteTokenCache implements TokenCacheInterface
{
    public function __construct(private readonly PDO $pdo, private readonly Crypto $crypto)
    {
    }

    public function get(): ?TokenData
    {
        $statement = $this->pdo->prepare('SELECT token_ciphertext, expires_at FROM ns_token_cache WHERE cache_key = :cache_key');
        $statement->execute([':cache_key' => 'service']);
        $row = $statement->fetch();
        if (!is_array($row)) {
            return null;
        }
        try {
            $json = $this->crypto->decrypt((string) $row['token_ciphertext']);
            $data = json_decode($json, true, 8, JSON_THROW_ON_ERROR);
            if (!is_array($data) || !isset($data['access_token'], $data['expires_at'])) {
                $this->clear();
                return null;
            }
            return new TokenData(
                (string) $data['access_token'],
                isset($data['refresh_token']) ? (string) $data['refresh_token'] : null,
                (int) $data['expires_at']
            );
        } catch (Throwable) {
            $this->clear();
            return null;
        }
    }

    public function put(TokenData $token): void
    {
        $json = json_encode([
            'access_token' => $token->accessToken,
            'refresh_token' => $token->refreshToken,
            'expires_at' => $token->expiresAt,
        ], JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
        $statement = $this->pdo->prepare(
            'INSERT INTO ns_token_cache (cache_key, token_ciphertext, expires_at, updated_at)
             VALUES (:cache_key, :token_ciphertext, :expires_at, :updated_at)
             ON CONFLICT(cache_key) DO UPDATE SET token_ciphertext = excluded.token_ciphertext,
                 expires_at = excluded.expires_at, updated_at = excluded.updated_at'
        );
        $statement->execute([
            ':cache_key' => 'service',
            ':token_ciphertext' => $this->crypto->encrypt($json),
            ':expires_at' => $token->expiresAt,
            ':updated_at' => gmdate('Y-m-d\TH:i:s\Z'),
        ]);
    }

    public function clear(): void
    {
        $statement = $this->pdo->prepare('DELETE FROM ns_token_cache WHERE cache_key = :cache_key');
        $statement->execute([':cache_key' => 'service']);
    }
}
