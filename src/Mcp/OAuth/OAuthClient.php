<?php

declare(strict_types=1);

namespace ADT\AiChat\Mcp\OAuth;

/**
 * An MCP client registered by dynamic client registration (RFC 7591) - Claude, Claude Code,
 * Cursor, ... A public client: no secret, the authorization code is protected by PKCE.
 * {@see OAuthClientTrait} maps the columns.
 */
interface OAuthClient
{
	public function getClientId(): string;

	/** Self-asserted by the client - the consent page shows the redirect host next to it. */
	public function getClientName(): string;

	/** @return list<string> */
	public function getRedirectUris(): array;
}
