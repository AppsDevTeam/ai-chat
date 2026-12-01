<?php

declare(strict_types=1);

use ADT\AiChat\Mcp\McpResponse;
use ADT\AiChat\Mcp\McpTokenPolicy;
use ADT\AiChat\Mcp\McpTokenTrait;
use ADT\AiChat\Mcp\OAuth\OAuthClient;
use ADT\AiChat\Mcp\OAuth\OAuthClientTrait;
use ADT\AiChat\Mcp\OAuth\OAuthCode;
use ADT\AiChat\Mcp\OAuth\OAuthCodeTrait;
use ADT\AiChat\Mcp\OAuth\OAuthException;
use ADT\AiChat\Mcp\OAuth\OAuthServer;
use ADT\AiChat\Mcp\OAuth\OAuthStore;
use ADT\AiChat\Mcp\OAuth\OAuthToken;
use ADT\AiChat\Mcp\OAuth\OAuthTokenTrait;

class OAuthServerTest extends \Codeception\Test\Unit
{
	private const VERIFIER = 'dBjftJeZ4CVP-mB92K27uhbUJU1p1r_wW1gFWFOEjXk-verifier-of-the-test';
	private const REDIRECT = 'https://claude.ai/api/mcp/auth_callback';

	private OAuthServerTestStore $store;

	private bool $ownerAllowed = true;

	protected function _before(): void
	{
		$this->store = new OAuthServerTestStore();
		$this->ownerAllowed = true;
	}

	private function server(): OAuthServer
	{
		$test = $this;
		$policy = new class ($test) implements McpTokenPolicy {
			public function __construct(private readonly OAuthServerTest $test)
			{
			}

			public function canSignIn(mixed $owner): bool
			{
				return true;
			}

			public function isAllowed(mixed $owner): bool
			{
				return $this->test->isOwnerAllowed();
			}

			public function runAs(mixed $owner, callable $handle): mixed
			{
				return $handle();
			}
		};

		return new OAuthServer(
			$this->store,
			issuer: 'https://example.com',
			resource: 'https://example.com/mcp',
			authorizationEndpoint: 'https://example.com/admin/oauth/authorize',
			tokenEndpoint: 'https://example.com/admin/oauth/token',
			registrationEndpoint: 'https://example.com/admin/oauth/register',
			policy: $policy,
		);
	}

	public function isOwnerAllowed(): bool
	{
		return $this->ownerAllowed;
	}

	private static function body(McpResponse $response): array
	{
		return json_decode((string) $response->body, true);
	}

	private static function challenge(string $verifier = self::VERIFIER): string
	{
		return rtrim(strtr(base64_encode(hash('sha256', $verifier, true)), '+/', '-_'), '=');
	}

	private function registerClient(array $redirectUris = [self::REDIRECT]): string
	{
		$response = $this->server()->register('POST', json_encode(['client_name' => 'Claude', 'redirect_uris' => $redirectUris, 'token_endpoint_auth_method' => 'client_secret_post']));
		$this->assertSame(201, $response->status);

		return self::body($response)['client_id'];
	}

	private function authorizationQuery(string $clientId, array $override = []): array
	{
		return $override + [
			'response_type' => 'code',
			'client_id' => $clientId,
			'redirect_uri' => self::REDIRECT,
			'code_challenge' => self::challenge(),
			'code_challenge_method' => 'S256',
			'state' => 'xyz',
			'resource' => 'https://example.com/mcp',
		];
	}

	/** @return array{string, array<string, string>} code and the whole redirect query */
	private function approvedCode(string $clientId, string $owner = 'jana'): array
	{
		$server = $this->server();
		$url = $server->approve($server->parseAuthorizationRequest($this->authorizationQuery($clientId)), $owner);
		$this->assertStringStartsWith(self::REDIRECT . '?', $url);
		parse_str((string) parse_url($url, PHP_URL_QUERY), $query);

		return [$query['code'], $query];
	}

	public function testMetadataPointsToTheAuthorizationServer(): void
	{
		$server = $this->server();

		$this->assertSame('https://example.com/.well-known/oauth-protected-resource/mcp', $server->getResourceMetadataUrl());
		$resource = self::body($server->protectedResourceMetadata());
		$this->assertSame('https://example.com/mcp', $resource['resource']);
		$this->assertSame(['https://example.com'], $resource['authorization_servers']);

		$metadata = self::body($server->authorizationServerMetadata());
		$this->assertSame('https://example.com', $metadata['issuer']);
		$this->assertSame(['S256'], $metadata['code_challenge_methods_supported']);
		$this->assertSame('https://example.com/admin/oauth/register', $metadata['registration_endpoint']);

		$unauthorized = $server->unauthorized();
		$this->assertSame(401, $unauthorized->status);
		$this->assertSame('Bearer realm="mcp", resource_metadata="https://example.com/.well-known/oauth-protected-resource/mcp"', $unauthorized->headers['WWW-Authenticate']);
	}

	public function testRegistrationMakesAPublicClient(): void
	{
		$response = $this->server()->register('POST', json_encode(['client_name' => "Claude\x07", 'redirect_uris' => [self::REDIRECT], 'token_endpoint_auth_method' => 'client_secret_post']));

		$body = self::body($response);
		$this->assertSame(201, $response->status);
		$this->assertSame('none', $body['token_endpoint_auth_method']);
		$this->assertSame('Claude', $body['client_name']);
		$this->assertSame('*', $response->headers['Access-Control-Allow-Origin']);
		$this->assertSame([self::REDIRECT], $this->store->clients[$body['client_id']]->getRedirectUris());
	}

	public function testRegistrationRefusesUnsafeRedirectUris(): void
	{
		foreach (['http://evil.example/cb', 'javascript:alert(1)', 'https://claude.ai/cb#frag', 'data:text/html,x', 'not a uri'] as $uri) {
			$response = $this->server()->register('POST', json_encode(['redirect_uris' => [$uri]]));
			$this->assertSame(400, $response->status, $uri);
			$this->assertSame('invalid_redirect_uri', self::body($response)['error'], $uri);
		}
		$this->assertSame(400, $this->server()->register('POST', '{"redirect_uris": []}')->status);
		$this->assertSame(400, $this->server()->register('POST', 'nonsense')->status);
		$this->assertSame(405, $this->server()->register('GET', '')->status);
		$this->assertSame([], $this->store->clients);

		foreach (['http://localhost:33418/callback', 'http://127.0.0.1/cb', 'cursor://anysphere.cursor-retrieval/oauth/callback'] as $uri) {
			$this->assertSame(201, $this->server()->register('POST', json_encode(['redirect_uris' => [$uri]]))->status, $uri);
		}
	}

	public function testUnknownClientOrRedirectIsNeverRedirected(): void
	{
		$clientId = $this->registerClient();

		foreach ([
			$this->authorizationQuery('unknown'),
			$this->authorizationQuery($clientId, ['redirect_uri' => 'https://evil.example/cb']),
		] as $query) {
			try {
				$this->server()->parseAuthorizationRequest($query);
				$this->fail('expected OAuthException');
			} catch (OAuthException $e) {
				$this->assertNull($e->getRedirectUrl());
			}
		}
	}

	public function testInvalidRequestOfAKnownClientGoesBackToIt(): void
	{
		$clientId = $this->registerClient();

		foreach ([
			['code_challenge' => null],
			['code_challenge_method' => 'plain'],
			['response_type' => 'token'],
			['resource' => 'https://other.example/mcp'],
		] as $override) {
			try {
				$this->server()->parseAuthorizationRequest(array_filter($this->authorizationQuery($clientId, $override)));
				$this->fail('expected OAuthException for ' . json_encode($override));
			} catch (OAuthException $e) {
				$url = (string) $e->getRedirectUrl('https://example.com');
				$this->assertStringStartsWith(self::REDIRECT . '?error=', $url);
				$this->assertStringContainsString('state=xyz', $url);
			}
		}
	}

	public function testDenyRedirectsWithAccessDenied(): void
	{
		$server = $this->server();
		$request = $server->parseAuthorizationRequest($this->authorizationQuery($this->registerClient()));

		$this->assertSame('claude.ai', $request->getRedirectHost());
		$this->assertStringContainsString('error=access_denied', $server->deny($request));
		$this->assertStringContainsString('iss=https%3A%2F%2Fexample.com', $server->deny($request));
	}

	public function testCodeExchangeIssuesTokensOnce(): void
	{
		$clientId = $this->registerClient();
		[$code, $query] = $this->approvedCode($clientId);
		$this->assertSame('xyz', $query['state']);
		$this->assertSame('https://example.com', $query['iss']);

		$response = $this->server()->token('POST', ['grant_type' => 'authorization_code', 'code' => $code, 'client_id' => $clientId, 'redirect_uri' => self::REDIRECT, 'code_verifier' => self::VERIFIER]);
		$body = self::body($response);
		$this->assertSame(200, $response->status, (string) $response->body);
		$this->assertSame('Bearer', $body['token_type']);
		$this->assertSame('no-store', $response->headers['Cache-Control']);

		$token = $this->store->tokens[0];
		$this->assertSame(hash('sha256', $body['access_token']), $token->getTokenHash());
		$this->assertSame(hash('sha256', $body['refresh_token']), $token->getRefreshTokenHash());
		$this->assertSame('jana', $token->getTokenOwner());
		$this->assertFalse($token->isExpired());

		$again = $this->server()->token('POST', ['grant_type' => 'authorization_code', 'code' => $code, 'client_id' => $clientId, 'code_verifier' => self::VERIFIER]);
		$this->assertSame('invalid_grant', self::body($again)['error']);
		$this->assertCount(1, $this->store->tokens);
	}

	public function testCodeExchangeChecksPkceClientAndExpiry(): void
	{
		$clientId = $this->registerClient();

		[$code] = $this->approvedCode($clientId);
		$this->assertSame('invalid_grant', self::body($this->server()->token('POST', ['grant_type' => 'authorization_code', 'code' => $code, 'client_id' => $clientId, 'code_verifier' => 'wrong-verifier-wrong-verifier-wrong-verifier']))['error']);

		[$code] = $this->approvedCode($clientId);
		$this->assertSame('invalid_grant', self::body($this->server()->token('POST', ['grant_type' => 'authorization_code', 'code' => $code, 'client_id' => 'another', 'code_verifier' => self::VERIFIER]))['error']);

		[$code] = $this->approvedCode($clientId);
		foreach ($this->store->codes as $stored) {
			$stored->setExpiresAt(new DateTimeImmutable('-1 second'));
		}
		$this->assertSame('invalid_grant', self::body($this->server()->token('POST', ['grant_type' => 'authorization_code', 'code' => $code, 'client_id' => $clientId, 'code_verifier' => self::VERIFIER]))['error']);

		$this->assertSame([], $this->store->tokens);
		$this->assertSame('unsupported_grant_type', self::body($this->server()->token('POST', ['grant_type' => 'password']))['error']);
	}

	public function testClientIdFromBasicAuthorization(): void
	{
		$clientId = $this->registerClient();
		[$code] = $this->approvedCode($clientId);

		$response = $this->server()->token('POST', ['grant_type' => 'authorization_code', 'code' => $code, 'code_verifier' => self::VERIFIER], 'Basic ' . base64_encode('another:secret'));
		$this->assertSame('invalid_grant', self::body($response)['error']);
	}

	public function testRefreshRotatesBothTokens(): void
	{
		$clientId = $this->registerClient();
		[$code] = $this->approvedCode($clientId);
		$first = self::body($this->server()->token('POST', ['grant_type' => 'authorization_code', 'code' => $code, 'client_id' => $clientId, 'code_verifier' => self::VERIFIER]));

		$response = $this->server()->token('POST', ['grant_type' => 'refresh_token', 'refresh_token' => $first['refresh_token'], 'client_id' => $clientId]);
		$second = self::body($response);
		$this->assertSame(200, $response->status, (string) $response->body);
		$this->assertNotSame($first['access_token'], $second['access_token']);
		$this->assertCount(1, $this->store->tokens);
		$this->assertSame(hash('sha256', $second['access_token']), $this->store->tokens[0]->getTokenHash());

		$reused = $this->server()->token('POST', ['grant_type' => 'refresh_token', 'refresh_token' => $first['refresh_token']]);
		$this->assertSame('invalid_grant', self::body($reused)['error']);

		$this->ownerAllowed = false;
		$refused = $this->server()->token('POST', ['grant_type' => 'refresh_token', 'refresh_token' => $second['refresh_token']]);
		$this->assertSame('invalid_grant', self::body($refused)['error']);
	}

	public function testLoopbackRedirectMayUseAnyPort(): void
	{
		$clientId = $this->registerClient(['http://localhost:33418/callback']);

		$request = $this->server()->parseAuthorizationRequest($this->authorizationQuery($clientId, ['redirect_uri' => 'http://localhost:51234/callback']));
		$this->assertSame('http://localhost:51234/callback', $request->redirectUri);

		$this->expectException(OAuthException::class);
		$this->server()->parseAuthorizationRequest($this->authorizationQuery($clientId, ['redirect_uri' => 'http://localhost:51234/other']));
	}

	public function testRedirectUriMayBeOmittedWithOneRegistered(): void
	{
		$clientId = $this->registerClient();
		$query = $this->authorizationQuery($clientId);
		unset($query['redirect_uri']);

		$this->assertSame(self::REDIRECT, $this->server()->parseAuthorizationRequest($query)->redirectUri);
	}
}

class OAuthServerTestClient implements OAuthClient
{
	use OAuthClientTrait;
}

class OAuthServerTestCode implements OAuthCode
{
	use OAuthCodeTrait;

	public function __construct(private readonly OAuthClient $client, private readonly mixed $owner)
	{
	}

	public function getClient(): OAuthClient
	{
		return $this->client;
	}

	public function getOwner(): mixed
	{
		return $this->owner;
	}
}

class OAuthServerTestToken implements OAuthToken
{
	use McpTokenTrait;
	use OAuthTokenTrait;

	public function __construct(private readonly OAuthClient $client, private readonly mixed $owner)
	{
		$this->name = $client->getClientName();
	}

	public function getId(): int
	{
		return 1;
	}

	public function getTokenOwner(): mixed
	{
		return $this->owner;
	}

	public function getOAuthClient(): OAuthClient
	{
		return $this->client;
	}
}

class OAuthServerTestStore implements OAuthStore
{
	/** @var array<string, OAuthServerTestClient> */
	public array $clients = [];

	/** @var array<string, OAuthServerTestCode> */
	public array $codes = [];

	/** @var list<OAuthServerTestToken> */
	public array $tokens = [];

	public function createClient(string $clientId, string $clientName, array $redirectUris): OAuthClient
	{
		return $this->clients[$clientId] = (new OAuthServerTestClient())
			->setClientId($clientId)
			->setClientName($clientName)
			->setRedirectUris($redirectUris)
			->setRegisteredAt(new DateTimeImmutable());
	}

	public function findClient(string $clientId): ?OAuthClient
	{
		return $this->clients[$clientId] ?? null;
	}

	public function createCode(OAuthClient $client, mixed $owner, string $codeHash, string $redirectUri, string $codeChallenge, ?string $scope, DateTimeImmutable $expiresAt): void
	{
		$this->codes[$codeHash] = (new OAuthServerTestCode($client, $owner))
			->setCodeHash($codeHash)
			->setRedirectUri($redirectUri)
			->setCodeChallenge($codeChallenge)
			->setScope($scope)
			->setExpiresAt($expiresAt);
	}

	public function consumeCode(string $codeHash): ?OAuthCode
	{
		$code = $this->codes[$codeHash] ?? null;
		unset($this->codes[$codeHash]);

		return $code;
	}

	public function createToken(OAuthClient $client, mixed $owner, string $tokenHash, DateTimeImmutable $expiresAt, string $refreshTokenHash, DateTimeImmutable $refreshExpiresAt): OAuthToken
	{
		$token = (new OAuthServerTestToken($client, $owner))
			->setTokenHash($tokenHash)
			->setExpiresAt($expiresAt)
			->setRefreshTokenHash($refreshTokenHash)
			->setRefreshExpiresAt($refreshExpiresAt);

		return $this->tokens[] = $token;
	}

	public function findTokenByRefreshHash(string $refreshTokenHash): ?OAuthToken
	{
		foreach ($this->tokens as $token) {
			if ($token->getRefreshTokenHash() === $refreshTokenHash) {
				return $token;
			}
		}

		return null;
	}

	public function saveToken(OAuthToken $token): void
	{
	}
}
