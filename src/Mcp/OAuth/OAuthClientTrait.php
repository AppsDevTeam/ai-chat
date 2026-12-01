<?php

declare(strict_types=1);

namespace ADT\AiChat\Mcp\OAuth;

use DateTimeImmutable;
use Doctrine\ORM\Mapping as ORM;

/**
 * Columns of an {@see OAuthClient}: client_id (unique), client_name, redirect_uris, registered_at.
 * The id stays in your entity. Leave the table out of the anonymized views.
 */
trait OAuthClientTrait
{
	#[ORM\Column(name: 'client_id', type: 'string', unique: true)]
	protected string $clientId;

	#[ORM\Column(name: 'client_name', type: 'string')]
	protected string $clientName;

	/** @var list<string> */
	#[ORM\Column(name: 'redirect_uris', type: 'json')]
	protected array $redirectUris = [];

	#[ORM\Column(name: 'registered_at', type: 'datetime_immutable')]
	protected DateTimeImmutable $registeredAt;

	public function getClientId(): string
	{
		return $this->clientId;
	}

	public function setClientId(string $clientId): static
	{
		$this->clientId = $clientId;
		return $this;
	}

	public function getClientName(): string
	{
		return $this->clientName;
	}

	public function setClientName(string $clientName): static
	{
		$this->clientName = $clientName;
		return $this;
	}

	/** @return list<string> */
	public function getRedirectUris(): array
	{
		return $this->redirectUris;
	}

	/** @param list<string> $redirectUris */
	public function setRedirectUris(array $redirectUris): static
	{
		$this->redirectUris = array_values($redirectUris);
		return $this;
	}

	public function getRegisteredAt(): DateTimeImmutable
	{
		return $this->registeredAt;
	}

	public function setRegisteredAt(DateTimeImmutable $registeredAt): static
	{
		$this->registeredAt = $registeredAt;
		return $this;
	}
}
