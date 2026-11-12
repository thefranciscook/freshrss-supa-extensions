<?php

return [
	'mcp' => [
		// consent page
		'consent_title' => 'Connect an AI assistant',
		'consent_question' => 'Let %s read your feeds?',
		'consent_can' => 'It will be able to list your feeds, and search and read every article stored in this FreshRSS account.',
		'consent_cannot' => 'It can’t change anything: no marking read, starring, subscribing or deleting.',
		'consent_returns' => 'After you answer, you go back to %s.',
		'consent_user' => 'Connecting as FreshRSS user %s.',
		'consent_revoke' => 'You can disconnect it any time under Administration → Extensions → MCP.',
		'allow' => 'Allow',
		'deny' => 'Deny',
		'unnamed_client' => 'An unnamed app',
		'consent_error' => 'This connection request can’t be used',
		'back' => 'Back to your feeds',
		// settings
		'intro' => 'Lets claude.ai, ChatGPT and other AI assistants that support MCP search and read your articles, so you can ask things like “which musicians come up in my feeds this year?” or “list everything Warren Ellis recommended lately”. Read-only. Each person connects with their own FreshRSS login.',
		'url' => 'Connector URL',
		'url_help' => 'Paste this where the assistant asks for an MCP server URL. Leave the OAuth client ID and secret empty: the assistant registers itself.',
		'api_disabled' => 'API access is turned off, so this URL won’t answer. Turn on “Allow API access” under Administration → Authentication.',
		'not_https' => 'This address isn’t HTTPS (or isn’t the public one): claude.ai and ChatGPT can only reach a public HTTPS address. Set base_url in data/config.php to your public https:// address.',
		'how' => 'How to connect',
		'how_claude' => '<strong>Claude</strong> (claude.ai, desktop, mobile): Settings → Connectors → Add custom connector → paste the URL → Connect, then Allow on the FreshRSS page that opens.',
		'how_chatgpt' => '<strong>ChatGPT</strong>: Settings → Apps & Connectors → Advanced settings → turn on Developer mode, then Create a connector with the URL and OAuth authentication.',
		'how_ask' => 'Then just ask in a chat, e.g. “Using FreshRSS, list the music artists mentioned in my feeds in the last month.”',
		'connected' => 'Connected assistants',
		'none_connected' => 'None yet.',
		'col_client' => 'Assistant',
		'col_user' => 'User',
		'col_since' => 'Connected',
		'col_used' => 'Last used',
		'revoke' => 'Disconnect',
		'redirect_hosts' => 'Allowed assistant sites',
		'redirect_hosts_help' => 'After someone clicks Allow, FreshRSS only sends them back to these sites (and their subdomains), plus http://localhost for desktop apps and the MCP Inspector. Separate with spaces. * allows any HTTPS site.',
	],
];
