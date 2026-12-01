<?php

declare(strict_types=1);

namespace ADT\AiChat\Mcp\OAuth;

use DateTimeImmutable;

/**
 * Persistence of {@see OAuthServer} - your entities. Every method that creates or changes
 * something writes it (flush) before returning.
 */
interface OAuthStore
{
	/** @param list<string> $redirectUris */
	public function createClient(string $clientId, string $clientName, array $redirectUris): OAuthClient;

	public function findClient(string $clientId): ?OAuthClient;

	public function createCode(OAuthClient $client, mixed $owner, string $codeHash, string $redirectUri, string $codeChallenge, ?string $scope, DateTimeImmutable $expiresAt): void;

	/** Finds the code by its hash and deletes it - a code is used at most once. */
	public function consumeCode(string $codeHash): ?OAuthCode;

	/**
	 * A new token of the owner for the client, with the given hashes and expirations.
	 */
	public function createToken(OAuthClient $client, mixed $owner, string $tokenHash, DateTimeImmutable $expiresAt, string $refreshTokenHash, DateTimeImmutable $refreshExpiresAt): OAuthToken;

	public function findTokenByRefreshHash(string $refreshTokenHash): ?OAuthToken;

	/** Writes the changes of a token (rotation). */
	public function saveToken(OAuthToken $token): void;
}
