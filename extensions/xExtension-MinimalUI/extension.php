<?php

declare(strict_types=1);

/**
 * Minimal UI: a stripped-down reading layout on top of the active theme.
 *
 * Most of the work is CSS (static/minimal.css). static/minimal.js only does
 * what CSS cannot: relocating the header/toolbar into the sidebar, folding the
 * state filters into one dropdown and rendering "x ago" dates.
 *
 * The layout is built around the reader view, so it becomes the default view once
 * (see useReaderView()); the user can still pick another one in Settings → Reading.
 *
 * A feed's own page (?get=f_<id>, reached by clicking the feed name under a title) gets
 * an Unsubscribe button in the top bar (navMenu() + Controllers/MinimalUIController.php).
 */
final class MinimalUIExtension extends Minz_Extension {

	#[\Override]
	public function init(): void {
		parent::init();
		$this->registerTranslates();
		$this->useReaderView();
		$this->fixFeedPagesWithRobots();

		// FreshRSS sends `Content-Security-Policy: default-src 'self'`, which rules out
		// Google Fonts and data: URIs, and ext.php refuses to serve .woff2. So the fonts
		// are streamed by our own controller: ?c=MinimalUI&a=font&f=<file>.woff2
		$this->registerController('MinimalUI');

		$this->registerHook(Minz_HookType::JsVars, [$this, 'jsVars']);
		$this->registerHook(Minz_HookType::NavMenu, [$this, 'navMenu']);

		Minz_View::appendStyle($this->getFileUrl('fonts.css', 'css'));
		Minz_View::appendStyle($this->getFileUrl('minimal.css', 'css'));
		Minz_View::appendScript($this->getFileUrl('minimal.js', 'js'));
	}

	/**
	 * Makes the reader view the default view (FreshRSS's Settings → Reading → Default view), once:
	 * choosing another view there afterwards sticks. The previous choice is kept for uninstall().
	 */
	private function useReaderView(): void {
		if (!FreshRSS_Auth::hasAccess() || $this->getUserConfigurationValue('reader_default') !== null) {
			return;
		}
		$conf = FreshRSS_Context::userConf();
		$previous = $conf->view_mode;
		$conf->view_mode = 'reader';
		$this->setUserConfigurationValue('reader_default', $previous);   // also saves the view mode
	}

	/**
	 * FreshRSS ≥ 1.26 answers every ?get=f_<id> with a 404 while "Allow search engine robots"
	 * (allow_robots) is on: Context::_get() skips the feed lookup then, and the database fallback
	 * it relied on was removed. Turning the option off for this request only (never saved) puts
	 * the lookup back. Its only other effect is the robots/description <meta> of that page.
	 */
	private function fixFeedPagesWithRobots(): void {
		if (FreshRSS_Context::hasSystemConf() && FreshRSS_Context::systemConf()->allow_robots
			&& str_starts_with(Minz_Request::paramString('get', plaintext: true), 'f_')) {
			FreshRSS_Context::systemConf()->allow_robots = false;
		}
	}

	/** Disabling the extension gives back the view it replaced, unless the user has changed it since. */
	#[\Override]
	public function uninstall(): string|bool {
		$previous = $this->getUserConfigurationValue('reader_default');
		if (FreshRSS_Auth::hasAccess() && is_string($previous)) {
			$conf = FreshRSS_Context::userConf();
			if ($conf->view_mode === 'reader') {
				$conf->view_mode = $previous;
			}
			$this->setUserConfigurationValue('reader_default', null);   // re-enabling applies it again
		}
		return true;
	}

	/**
	 * On a single feed's page: its name (minimal.js moves it next to ☰) and an Unsubscribe button.
	 * minimal.js asks for confirmation before the form is sent. (Not FreshRSS's own `confirm` class:
	 * main.js ignores its data-str-confirm and would only show a generic message.)
	 */
	public function navMenu(): string {
		if (!FreshRSS_Auth::hasAccess() || Minz_Request::controllerName() !== 'index' || !FreshRSS_Context::isFeed()) {
			return '';
		}
		$id = (int)FreshRSS_Context::$current_get['feed'];
		$feed = FreshRSS_Category::findFeed(FreshRSS_Context::categories(), $id);
		if ($feed === null) {
			return '';
		}
		$name = htmlspecialchars($feed->name(), ENT_COMPAT, 'UTF-8');
		$label = _t('ext.minimal_ui.unsubscribe');
		$confirm = htmlspecialchars(_t('ext.minimal_ui.unsubscribe_confirm', $feed->name()), ENT_COMPAT, 'UTF-8');
		$action = Minz_Url::display(['c' => 'MinimalUI', 'a' => 'unsubscribe', 'params' => ['id' => $id]]);
		return '<span class="mui-feed-name" title="' . $name . '">' . $name . '</span>'
			. '<form class="mui-feed-actions" method="post" action="' . $action . '">'
			. '<input type="hidden" name="_csrf" value="' . FreshRSS_Auth::csrfToken() . '" />'
			. '<button type="submit" class="btn mui-unsubscribe" data-mui-confirm="' . $confirm . '"'
			. ' title="' . $label . '">' . $label . '</button>'
			. '</form>';
	}

	/**
	 * @param array<string,mixed> $vars
	 * @return array<string,mixed>
	 */
	public function jsVars(array $vars): array {
		$vars['minimal_ui'] = [
			'filter' => _t('gen.action.filter'),
			'search' => _t('ext.minimal_ui.search'),
			'feeds' => _t('ext.minimal_ui.feeds'),
			'manage' => _t('ext.minimal_ui.manage'),
		];
		return $vars;
	}
}
