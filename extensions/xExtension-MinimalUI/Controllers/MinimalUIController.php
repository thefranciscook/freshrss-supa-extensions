<?php

declare(strict_types=1);

/**
 * fontAction: serves the bundled Fira Sans files from ../fonts (same origin, so CSP allows them).
 * unsubscribeAction: the Unsubscribe button on a feed's page.
 */
final class FreshExtension_MinimalUI_Controller extends FreshRSS_ActionController {

	public function fontAction(): void {
		$name = Minz_Request::paramString('f');
		$path = dirname(__DIR__) . '/fonts/' . $name;
		if (preg_match('/^[a-z0-9-]+\.woff2$/', $name) !== 1 || !is_file($path)) {
			header('HTTP/1.1 404 Not Found');
			exit('Not Found');
		}

		header('Content-Type: font/woff2');
		// One year, private: the URL carries a version param for cache-busting.
		if (!httpConditional((int)filemtime($path), cacheSeconds: 31536000, cachePrivacy: 2)) {
			header('Content-Length: ' . filesize($path));
			readfile($path);
		}
		exit();
	}

	/**
	 * POST id=<feed id> → deletes the feed (and its articles), then back to the main stream in the
	 * user's default view. FreshRSS rejects POSTs without a valid _csrf before we get here.
	 * The core's own ?c=feed&a=delete can only return to the subscription page or the normal view.
	 */
	public function unsubscribeAction(): void {
		if (!FreshRSS_Auth::hasAccess()) {
			Minz_Error::error(403);
			return;
		}
		$home = ['c' => 'index', 'a' => 'index'];
		if (!Minz_Request::isPost()) {
			Minz_Request::forward($home, true);
			return;
		}
		$id = Minz_Request::paramInt('id');
		$feed = FreshRSS_Factory::createFeedDao()->searchById($id);
		if ($feed !== null && FreshRSS_feed_Controller::deleteFeed($id)) {
			Minz_Request::good(_t('ext.minimal_ui.unsubscribed', $feed->name()), $home);
		} else {
			Minz_Request::bad(_t('feedback.sub.feed.error'), $home);
		}
	}
}
