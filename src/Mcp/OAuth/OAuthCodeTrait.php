<?php

declare(strict_types=1);

namespace ADT\AiChat\Mcp\OAuth;

use DateTimeImmutable;
use Doctrine\ORM\Mapping as ORM;

/**
 * Columns of an {@see OAuthCode}: code_hash (unique), redirect_uri, code_challenge, scope, expires_at.
 * The id, the client and the owner associations stay in your entity.
 */
trait OAuthCodeTrait
{
	#[ORM\Column(name: 'code_hash', type: 'string', unique: true)]
	protected string $codeHash;

	#[ORM\Column(name: 'redirect_uri', type: 'text')]
	protected string $redirectUri;

	#[ORM\Column(name: 'code_challenge', type: 'string')]
	protected string $codeChallenge;

	#[ORM\Column(name: 'scope', type: 'string', nullable: true)]
	protected ?string $scope = null;

	#[ORM\Column(name: 'expires_at', type: 'datetime_immutable')]
	protected DateTimeImmutable $expiresAt;

	public function getCodeHash(): string
	{
		return $this->codeHash;
	}

	public function setCodeHash(string $codeHash): static
	{
		$this->codeHash = $codeHash;
		return $this;
	}

	public function getRedirectUri(): string
	{
		return $this->redirectUri;
	}

	public function setRedirectUri(string $redirectUri): static
	{
		$this->redirectUri = $redirectUri;
		return $this;
	}

	public function getCodeChallenge(): string
	{
		return $this->codeChallenge;
	}

	public function setCodeChallenge(string $codeChallenge): static
	{
		$this->codeChallenge = $codeChallenge;
		return $this;
	}

	public function getScope(): ?string
	{
		return $this->scope;
	}

	public function setScope(?string $scope): static
	{
		$this->scope = $scope;
		return $this;
	}

	public function getExpiresAt(): DateTimeImmutable
	{
		return $this->expiresAt;
	}

	public function setExpiresAt(DateTimeImmutable $expiresAt): static
	{
		$this->expiresAt = $expiresAt;
		return $this;
	}
}
