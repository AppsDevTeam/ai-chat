<?php

declare(strict_types=1);

namespace ADT\AiChat\Mcp\OAuth;

use ADT\AiChat\Mcp\McpToken;
use DateTimeImmutable;

/**
 * An {@see McpToken} issued by OAuth: the access token is the token of the row (checked by
 * McpTokenAuthenticator as any personal token), the refresh token rotates it. One row = one
 * connected client; deleting it disconnects the client. {@see OAuthTokenTrait} maps the columns.
 */
interface OAuthToken extends McpToken
{
	public function getOAuthClient(): ?OAuthClient;

	public function setTokenHash(?string $tokenHash): static;

	public function setExpiresAt(?DateTimeImmutable $expiresAt): static;

	public function getRefreshTokenHash(): ?string;

	public function setRefreshTokenHash(?string $refreshTokenHash): static;

	public function getRefreshExpiresAt(): ?DateTimeImmutable;

	public function setRefreshExpiresAt(?DateTimeImmutable $refreshExpiresAt): static;
}
