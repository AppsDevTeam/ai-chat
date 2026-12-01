<?php

declare(strict_types=1);

namespace ADT\AiChat\Mcp\OAuth;

/**
 * A validated authorization request ({@see OAuthServer::parseAuthorizationRequest()}) - what the
 * consent page shows and what {@see OAuthServer::approve()} turns into a code.
 */
final class AuthorizationRequest
{
	public function __construct(
		public readonly OAuthClient $client,
		public readonly string $redirectUri,
		public readonly string $codeChallenge,
		public readonly ?string $state,
		public readonly ?string $scope,
	) {
	}

	/** Where the user goes after the consent - show it, the client name is self-asserted. */
	public function getRedirectHost(): string
	{
		return self::hostOf($this->redirectUri);
	}

	public static function hostOf(string $uri): string
	{
		$parts = parse_url($uri);

		return ($parts['host'] ?? null) !== null ? $parts['host'] : ($parts['scheme'] ?? '') . ':';
	}
}
