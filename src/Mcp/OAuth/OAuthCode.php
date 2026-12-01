<?php

declare(strict_types=1);

namespace ADT\AiChat\Mcp\OAuth;

use DateTimeImmutable;

/**
 * An authorization code waiting for the token request: single use, short-lived, bound to the
 * client, its redirect URI and the PKCE challenge. Only a hash of the code is stored.
 * {@see OAuthCodeTrait} maps the columns, the client and owner associations stay in your entity.
 */
interface OAuthCode
{
	public function getClient(): OAuthClient;

	/** The user who approved the client. */
	public function getOwner(): mixed;

	public function getRedirectUri(): string;

	/** BASE64URL(SHA256(code_verifier)) */
	public function getCodeChallenge(): string;

	public function getScope(): ?string;

	public function getExpiresAt(): DateTimeImmutable;
}
