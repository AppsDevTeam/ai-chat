<?php

declare(strict_types=1);

namespace ADT\AiChat\Mcp\OAuth;

use DateTimeImmutable;
use Doctrine\ORM\Mapping as ORM;

/**
 * Refresh token columns of an {@see OAuthToken} (next to {@see \ADT\AiChat\Mcp\McpTokenTrait}):
 * refresh_token_hash (unique), refresh_expires_at. The client association stays in your entity.
 */
trait OAuthTokenTrait
{
	#[ORM\Column(name: 'refresh_token_hash', type: 'string', unique: true, nullable: true)]
	protected ?string $refreshTokenHash = null;

	#[ORM\Column(name: 'refresh_expires_at', type: 'datetime_immutable', nullable: true)]
	protected ?DateTimeImmutable $refreshExpiresAt = null;

	public function getRefreshTokenHash(): ?string
	{
		return $this->refreshTokenHash;
	}

	public function setRefreshTokenHash(?string $refreshTokenHash): static
	{
		$this->refreshTokenHash = $refreshTokenHash;
		return $this;
	}

	public function getRefreshExpiresAt(): ?DateTimeImmutable
	{
		return $this->refreshExpiresAt;
	}

	public function setRefreshExpiresAt(?DateTimeImmutable $refreshExpiresAt): static
	{
		$this->refreshExpiresAt = $refreshExpiresAt;
		return $this;
	}
}
