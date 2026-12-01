<?php

declare(strict_types=1);

namespace ADT\AiChat\Mcp\OAuth;

use ADT\AiChat\Mcp\McpResponse;
use ADT\AiChat\Mcp\McpTokenGenerator;
use ADT\AiChat\Mcp\McpTokenPolicy;
use DateTimeImmutable;

/**
 * OAuth 2.1 authorization server for an MCP server (MCP authorization spec): protected resource
 * metadata (RFC 9728), authorization server metadata (RFC 8414), dynamic client registration
 * (RFC 7591), authorization code with PKCE S256 and rotating refresh tokens. Clients like
 * claude.ai connectors then need just the URL of the MCP server - the user signs in and approves.
 *
 * Framework neutral: your controllers map requests on the methods and {@see McpResponse} back;
 * the consent page (sign-in, approve / deny) is yours - {@see parseAuthorizationRequest()},
 * then {@see approve()} or {@see deny()}. Access tokens are {@see OAuthToken}s - McpTokens, so
 * McpTokenAuthenticator accepts them like personal tokens.
 */
final class OAuthServer
{
	public const CODE_TTL_SECONDS = 600;

	/** Token responses must not be cached (RFC 6749 5.1). */
	public const NO_STORE_HEADERS = ['Cache-Control' => 'no-store', 'Pragma' => 'no-cache'];

	/** Browser-based MCP clients (MCP Inspector) call the metadata, registration and token endpoints cross-origin; no cookies are involved. */
	public const CORS_HEADERS = [
		'Access-Control-Allow-Origin' => '*',
		'Access-Control-Allow-Methods' => 'GET, POST, OPTIONS',
		'Access-Control-Allow-Headers' => 'Authorization, Content-Type, MCP-Protocol-Version',
	];

	private const MAX_REDIRECT_URIS = 10;
	private const MAX_URI_LENGTH = 2000;
	private const MAX_CLIENT_NAME_LENGTH = 100;

	/**
	 * @param string $issuer origin of the authorization server, e.g. https://example.com (no trailing slash)
	 * @param string $resource URL of the MCP endpoint, e.g. https://example.com/mcp
	 * @param ?McpTokenPolicy $policy refreshing a token checks the owner may still sign in and use MCP
	 */
	public function __construct(
		private readonly OAuthStore $store,
		private readonly string $issuer,
		private readonly string $resource,
		private readonly string $authorizationEndpoint,
		private readonly string $tokenEndpoint,
		private readonly string $registrationEndpoint,
		private readonly ?McpTokenPolicy $policy = null,
		private readonly int $accessTokenTtlSeconds = 3600,
		private readonly int $refreshTokenTtlSeconds = 90 * 86400,
		private readonly ?string $resourceName = null,
	) {
	}

	public function getResource(): string
	{
		return $this->resource;
	}

	/**
	 * Where the protected resource metadata of the MCP endpoint lives (RFC 9728 3.1): the path of the
	 * resource is appended to the well-known path, e.g. /.well-known/oauth-protected-resource/mcp.
	 */
	public function getResourceMetadataUrl(): string
	{
		$parts = parse_url($this->resource);
		$origin = $parts['scheme'] . '://' . $parts['host'] . (isset($parts['port']) ? ':' . $parts['port'] : '');

		return $origin . '/.well-known/oauth-protected-resource' . rtrim($parts['path'] ?? '', '/');
	}

	/**
	 * 401 of the MCP endpoint - the WWW-Authenticate header tells the client where the metadata is,
	 * from there it finds the authorization server.
	 */
	public function unauthorized(string $message = 'Unauthorized'): McpResponse
	{
		return McpResponse::unauthorized($message, resourceMetadataUrl: $this->getResourceMetadataUrl());
	}

	public function protectedResourceMetadata(): McpResponse
	{
		return $this->json(array_filter([
			'resource' => $this->resource,
			'authorization_servers' => [$this->issuer],
			'bearer_methods_supported' => ['header'],
			'resource_name' => $this->resourceName,
		], fn($value) => $value !== null));
	}

	public function authorizationServerMetadata(): McpResponse
	{
		return $this->json([
			'issuer' => $this->issuer,
			'authorization_endpoint' => $this->authorizationEndpoint,
			'token_endpoint' => $this->tokenEndpoint,
			'registration_endpoint' => $this->registrationEndpoint,
			'response_types_supported' => ['code'],
			'grant_types_supported' => ['authorization_code', 'refresh_token'],
			'code_challenge_methods_supported' => ['S256'],
			'token_endpoint_auth_methods_supported' => ['none'],
			'authorization_response_iss_parameter_supported' => true,
		]);
	}

	/** CORS preflight of the metadata, registration and token endpoints. */
	public function preflight(): McpResponse
	{
		return new McpResponse(204, null, self::CORS_HEADERS);
	}

	/**
	 * Dynamic client registration (RFC 7591). Every client is public (token_endpoint_auth_method
	 * none) whatever it asks for - the server may override the requested metadata and the code is
	 * bound to PKCE.
	 */
	public function register(string $httpMethod, string $body): McpResponse
	{
		if (strtoupper($httpMethod) === 'OPTIONS') {
			return $this->preflight();
		}
		if (strtoupper($httpMethod) !== 'POST') {
			return new McpResponse(405, null, ['Allow' => 'POST, OPTIONS'] + self::CORS_HEADERS);
		}

		try {
			$metadata = json_decode($body, true, 16, JSON_THROW_ON_ERROR);
		} catch (\JsonException) {
			return (new OAuthException('invalid_client_metadata', 'The body must be a JSON object'))->toResponse();
		}
		if (!is_array($metadata)) {
			return (new OAuthException('invalid_client_metadata', 'The body must be a JSON object'))->toResponse();
		}

		$redirectUris = $metadata['redirect_uris'] ?? null;
		if (!is_array($redirectUris) || $redirectUris === [] || count($redirectUris) > self::MAX_REDIRECT_URIS) {
			return (new OAuthException('invalid_redirect_uri', 'redirect_uris must list 1 to ' . self::MAX_REDIRECT_URIS . ' URIs'))->toResponse();
		}
		foreach ($redirectUris as $uri) {
			if (!is_string($uri) || !self::isValidRedirectUri($uri)) {
				return (new OAuthException('invalid_redirect_uri', 'Redirect URI not allowed: https, http on a loopback address or a private-use scheme, without a fragment'))->toResponse();
			}
		}

		$name = is_string($metadata['client_name'] ?? null) ? $metadata['client_name'] : '';
		$name = mb_substr(trim(preg_replace('/[\x00-\x1F\x7F]+/u', ' ', $name) ?? ''), 0, self::MAX_CLIENT_NAME_LENGTH);
		if ($name === '') {
			$name = AuthorizationRequest::hostOf($redirectUris[0]);
		}

		$client = $this->store->createClient(McpTokenGenerator::generate(), $name, array_values($redirectUris));

		return $this->json([
			'client_id' => $client->getClientId(),
			'client_id_issued_at' => time(),
			'client_name' => $client->getClientName(),
			'redirect_uris' => $client->getRedirectUris(),
			'grant_types' => ['authorization_code', 'refresh_token'],
			'response_types' => ['code'],
			'token_endpoint_auth_method' => 'none',
		], 201);
	}

	/**
	 * Validates the query of the authorization endpoint. An exception with a redirect URI goes back
	 * to the client ({@see OAuthException::getRedirectUrl()}), one without it is shown to the user.
	 *
	 * @param array<string, mixed> $query
	 * @throws OAuthException
	 */
	public function parseAuthorizationRequest(array $query): AuthorizationRequest
	{
		$clientId = self::param($query, 'client_id');
		$client = $clientId !== null ? $this->store->findClient($clientId) : null;
		if ($client === null) {
			throw new OAuthException('invalid_client', 'Unknown client - remove the connector and add it again');
		}

		$redirectUri = self::param($query, 'redirect_uri');
		if ($redirectUri === null) {
			if (count($client->getRedirectUris()) !== 1) {
				throw new OAuthException('invalid_request', 'redirect_uri is required');
			}
			$redirectUri = $client->getRedirectUris()[0];
		} elseif (!self::matchesRegisteredRedirectUri($redirectUri, $client->getRedirectUris())) {
			throw new OAuthException('invalid_request', 'redirect_uri is not registered for this client');
		}

		$state = self::param($query, 'state');
		$error = fn(string $error, string $description) => new OAuthException($error, $description, 400, $redirectUri, $state);

		if (self::param($query, 'response_type') !== 'code') {
			throw $error('unsupported_response_type', 'Only response_type=code is supported');
		}
		$challenge = self::param($query, 'code_challenge');
		if ($challenge === null || !preg_match('/^[A-Za-z0-9_-]{43}$/', $challenge)) {
			throw $error('invalid_request', 'PKCE is required: code_challenge (S256)');
		}
		if (self::param($query, 'code_challenge_method') !== 'S256') {
			throw $error('invalid_request', 'Only code_challenge_method=S256 is supported');
		}
		$resource = self::param($query, 'resource');
		if ($resource !== null && !$this->isOwnResource($resource)) {
			throw $error('invalid_target', 'Unknown resource ' . $resource);
		}

		return new AuthorizationRequest($client, $redirectUri, $challenge, $state, self::param($query, 'scope'));
	}

	/**
	 * The user approved the client: a code for the owner, returned as the redirect URL to send the
	 * browser to.
	 */
	public function approve(AuthorizationRequest $request, mixed $owner): string
	{
		$code = McpTokenGenerator::generate();
		$this->store->createCode(
			$request->client,
			$owner,
			McpTokenGenerator::hash($code),
			$request->redirectUri,
			$request->codeChallenge,
			$request->scope,
			new DateTimeImmutable('+' . self::CODE_TTL_SECONDS . ' seconds'),
		);

		return self::appendQuery($request->redirectUri, array_filter([
			'code' => $code,
			'state' => $request->state,
			'iss' => $this->issuer,
		], fn($value) => $value !== null));
	}

	/** The user refused the client: the redirect URL with access_denied. */
	public function deny(AuthorizationRequest $request): string
	{
		return (string) (new OAuthException('access_denied', 'The user denied the request', 400, $request->redirectUri, $request->state))->getRedirectUrl($this->issuer);
	}

	/**
	 * The token endpoint: grant_type authorization_code (with the PKCE verifier) or refresh_token
	 * (rotates both tokens).
	 *
	 * @param array<string, mixed> $params the form-urlencoded body
	 * @param ?string $authorization the Authorization header (client_secret_basic of clients that
	 *     ignore the registered method - only the client_id is read from it)
	 */
	public function token(string $httpMethod, array $params, ?string $authorization = null): McpResponse
	{
		if (strtoupper($httpMethod) === 'OPTIONS') {
			return $this->preflight();
		}
		if (strtoupper($httpMethod) !== 'POST') {
			return new McpResponse(405, null, ['Allow' => 'POST, OPTIONS'] + self::CORS_HEADERS);
		}

		try {
			$clientId = self::param($params, 'client_id') ?? self::basicClientId($authorization);

			return match (self::param($params, 'grant_type')) {
				'authorization_code' => $this->exchangeCode($params, $clientId),
				'refresh_token' => $this->refresh($params, $clientId),
				default => throw new OAuthException('unsupported_grant_type', 'Supported grant types: authorization_code, refresh_token'),
			};
		} catch (OAuthException $e) {
			return $e->toResponse();
		}
	}

	/**
	 * @param array<string, mixed> $params
	 */
	private function exchangeCode(array $params, ?string $clientId): McpResponse
	{
		$codeValue = self::param($params, 'code') ?? throw new OAuthException('invalid_request', 'code is required');
		$verifier = self::param($params, 'code_verifier') ?? throw new OAuthException('invalid_request', 'code_verifier is required');

		$code = $this->store->consumeCode(McpTokenGenerator::hash($codeValue));
		if ($code === null || $code->getExpiresAt() <= new DateTimeImmutable()) {
			throw new OAuthException('invalid_grant', 'The code is invalid, expired or already used');
		}
		if ($clientId !== null && $clientId !== $code->getClient()->getClientId()) {
			throw new OAuthException('invalid_grant', 'The code was issued to another client');
		}
		$redirectUri = self::param($params, 'redirect_uri');
		if ($redirectUri !== null && $redirectUri !== $code->getRedirectUri()) {
			throw new OAuthException('invalid_grant', 'redirect_uri does not match the authorization request');
		}
		if (!hash_equals($code->getCodeChallenge(), self::s256($verifier))) {
			throw new OAuthException('invalid_grant', 'PKCE verification failed');
		}
		$this->assertOwnerAllowed($code->getOwner());

		[$accessToken, $refreshToken, $expiresAt, $refreshExpiresAt] = $this->newTokens();
		$this->store->createToken(
			$code->getClient(),
			$code->getOwner(),
			McpTokenGenerator::hash($accessToken),
			$expiresAt,
			McpTokenGenerator::hash($refreshToken),
			$refreshExpiresAt,
		);

		return $this->tokenResponse($accessToken, $refreshToken, $code->getScope());
	}

	/**
	 * @param array<string, mixed> $params
	 */
	private function refresh(array $params, ?string $clientId): McpResponse
	{
		$refreshValue = self::param($params, 'refresh_token') ?? throw new OAuthException('invalid_request', 'refresh_token is required');

		$token = $this->store->findTokenByRefreshHash(McpTokenGenerator::hash($refreshValue));
		$expiresAt = $token?->getRefreshExpiresAt();
		if ($token === null || $expiresAt === null || $expiresAt <= new DateTimeImmutable()) {
			throw new OAuthException('invalid_grant', 'The refresh token is invalid or expired');
		}
		if ($clientId !== null && $clientId !== $token->getOAuthClient()?->getClientId()) {
			throw new OAuthException('invalid_grant', 'The refresh token was issued to another client');
		}
		$this->assertOwnerAllowed($token->getTokenOwner());

		[$accessToken, $refreshToken, $accessExpiresAt, $refreshExpiresAt] = $this->newTokens();
		$token->setTokenHash(McpTokenGenerator::hash($accessToken))
			->setExpiresAt($accessExpiresAt)
			->setRefreshTokenHash(McpTokenGenerator::hash($refreshToken))
			->setRefreshExpiresAt($refreshExpiresAt);
		$this->store->saveToken($token);

		return $this->tokenResponse($accessToken, $refreshToken, self::param($params, 'scope'));
	}

	private function assertOwnerAllowed(mixed $owner): void
	{
		if ($owner === null || ($this->policy !== null && (!$this->policy->canSignIn($owner) || !$this->policy->isAllowed($owner)))) {
			throw new OAuthException('invalid_grant', 'The user can no longer use the MCP server');
		}
	}

	/**
	 * @return array{string, string, DateTimeImmutable, DateTimeImmutable}
	 */
	private function newTokens(): array
	{
		return [
			McpTokenGenerator::generate(),
			McpTokenGenerator::generate(),
			new DateTimeImmutable('+' . $this->accessTokenTtlSeconds . ' seconds'),
			new DateTimeImmutable('+' . $this->refreshTokenTtlSeconds . ' seconds'),
		];
	}

	private function tokenResponse(string $accessToken, string $refreshToken, ?string $scope): McpResponse
	{
		$response = $this->json(array_filter([
			'access_token' => $accessToken,
			'token_type' => 'Bearer',
			'expires_in' => $this->accessTokenTtlSeconds,
			'refresh_token' => $refreshToken,
			'scope' => $scope,
		], fn($value) => $value !== null));

		return new McpResponse($response->status, $response->body, $response->headers + self::NO_STORE_HEADERS);
	}

	/**
	 * @param array<mixed> $payload
	 */
	private function json(array $payload, int $status = 200): McpResponse
	{
		$response = McpResponse::json($payload, $status);

		return new McpResponse($response->status, $response->body, $response->headers + self::CORS_HEADERS);
	}

	private function isOwnResource(string $resource): bool
	{
		return in_array(rtrim($resource, '/'), [rtrim($this->resource, '/'), rtrim($this->issuer, '/')], true);
	}

	/**
	 * https anywhere, http only on a loopback address (native clients, RFC 8252 7.3), or a
	 * private-use scheme of an app (cursor://, vscode://, RFC 8252 7.1). Never a fragment.
	 */
	public static function isValidRedirectUri(string $uri): bool
	{
		if (strlen($uri) > self::MAX_URI_LENGTH || str_contains($uri, '#')) {
			return false;
		}
		$parts = parse_url($uri);
		$scheme = strtolower($parts['scheme'] ?? '');
		if ($parts === false || $scheme === '') {
			return false;
		}

		return match (true) {
			$scheme === 'https' => ($parts['host'] ?? '') !== '',
			$scheme === 'http' => self::isLoopback($parts['host'] ?? ''),
			in_array($scheme, ['javascript', 'data', 'file', 'vbscript', 'about', 'blob', 'ftp', 'ws', 'wss'], true) => false,
			default => (bool) preg_match('/^[a-z][a-z0-9+.-]*$/', $scheme),
		};
	}

	/**
	 * Exact match, except the port of a loopback redirect URI - a native client listens on
	 * whatever port is free at the time of the request (RFC 8252 7.3).
	 *
	 * @param list<string> $registered
	 */
	public static function matchesRegisteredRedirectUri(string $uri, array $registered): bool
	{
		if (in_array($uri, $registered, true)) {
			return true;
		}
		$parts = parse_url($uri);
		if ($parts === false || strtolower($parts['scheme'] ?? '') !== 'http' || !self::isLoopback($parts['host'] ?? '')) {
			return false;
		}
		foreach ($registered as $candidate) {
			$candidateParts = parse_url($candidate);
			if ($candidateParts !== false && self::withoutPort($candidateParts) === self::withoutPort($parts)) {
				return true;
			}
		}

		return false;
	}

	/**
	 * @param array<string, string> $params
	 */
	public static function appendQuery(string $uri, array $params): string
	{
		return $uri . (str_contains($uri, '?') ? '&' : '?') . http_build_query($params, '', '&', PHP_QUERY_RFC3986);
	}

	/**
	 * @param array<string, int|string> $parts
	 * @return array<string, int|string>
	 */
	private static function withoutPort(array $parts): array
	{
		unset($parts['port']);
		$parts['scheme'] = strtolower((string) ($parts['scheme'] ?? ''));
		$parts['host'] = strtolower((string) ($parts['host'] ?? ''));

		return $parts;
	}

	private static function isLoopback(string $host): bool
	{
		return in_array(strtolower(trim($host, '[]')), ['localhost', '127.0.0.1', '::1'], true);
	}

	private static function s256(string $verifier): string
	{
		return rtrim(strtr(base64_encode(hash('sha256', $verifier, true)), '+/', '-_'), '=');
	}

	/**
	 * @param array<string, mixed> $params
	 */
	private static function param(array $params, string $name): ?string
	{
		$value = $params[$name] ?? null;

		return is_string($value) && $value !== '' ? $value : null;
	}

	private static function basicClientId(?string $authorization): ?string
	{
		if ($authorization === null || !preg_match('/^Basic\s+(\S+)$/i', trim($authorization), $m)) {
			return null;
		}
		$decoded = base64_decode($m[1], true);

		return $decoded !== false && $decoded !== '' ? urldecode(explode(':', $decoded, 2)[0]) : null;
	}
}
