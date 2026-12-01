<?php

declare(strict_types=1);

namespace ADT\AiChat\Mcp\OAuth;

use ADT\AiChat\Mcp\McpResponse;

/**
 * An OAuth error (RFC 6749 error codes). With {@see $redirectUri} the authorization endpoint sends
 * it back to the client; without it (unknown client, bad redirect URI) it must be shown to the user
 * and never redirected.
 */
final class OAuthException extends \RuntimeException
{
	public function __construct(
		public readonly string $error,
		public readonly string $description,
		public readonly int $status = 400,
		public readonly ?string $redirectUri = null,
		public readonly ?string $state = null,
	) {
		parent::__construct($description, $status);
	}

	public function getRedirectUrl(?string $issuer = null): ?string
	{
		if ($this->redirectUri === null) {
			return null;
		}

		return OAuthServer::appendQuery($this->redirectUri, array_filter([
			'error' => $this->error,
			'error_description' => $this->description,
			'state' => $this->state,
			'iss' => $issuer,
		], fn($value) => $value !== null));
	}

	public function toResponse(): McpResponse
	{
		$response = McpResponse::json(['error' => $this->error, 'error_description' => $this->description], $this->status);

		return new McpResponse($response->status, $response->body, $response->headers + OAuthServer::NO_STORE_HEADERS + OAuthServer::CORS_HEADERS);
	}
}
