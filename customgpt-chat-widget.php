<?php
/**
 * Plugin Name: CustomGPT Chat Widget
 * Description: Renders the CustomGPT.ai starter-kit chat widget via a [customgpt_chat] shortcode, self-hosted from this plugin's dist/widget/ folder (not jsDelivr). The widget renders directly into the page DOM (no iframe), so it's styleable with plain CSS. API requests are routed through a server-side proxy so the API key never reaches the browser.
 * Version: 2.20.14
 * Author: ADAPT
 * Update URI: https://github.com/johnbadapt23/adapt_customgpt_plugin
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit; // No direct access.
}

/*
 * Kept in sync with the "Version:" header above on every release -
 * used only to salt proxy_citation_request()'s per-citation transient
 * cache key (see CUSTOMGPT_WIDGET_CITATION_CACHE_SALT below), so a
 * citation-rewriting-logic change (like the one that introduced this
 * constant) can never be masked for up to a day by a stale cached
 * response computed under the previous version's rules - confirmed
 * live: v2.20.7's protected-reports rewrite was deployed and the
 * widget was still showing the old, unrewritten URL for an already-
 * cached citation, because nothing previously invalidated that cache
 * on update.
 */
define( 'CUSTOMGPT_WIDGET_VERSION', '2.20.14' );

/*
 * Credentials.
 *
 * The API key is only ever used server-side, inside
 * CustomGPT_Chat_Widget_Plugin::handle_proxy(). It is never printed
 * into a <script> tag or sent to the browser.
 *
 * This plugin's source lives in a GitHub repo, so there is no
 * hardcoded key/agent-id here (anything in this file could end up
 * publicly readable). Configure both under Settings -> CustomGPT Chat
 * Widget in wp-admin (stored in this site's options table, never
 * committed to the repo). Power users can still override either one
 * with a wp-config.php constant (takes precedence over the settings
 * page):
 *   define( 'CUSTOMGPT_WIDGET_AGENT_ID', 'your-agent-id' );
 *   define( 'CUSTOMGPT_WIDGET_API_KEY', 'your-api-key' );
 *
 * If neither source has a value, the shortcode shows an admin-only
 * notice instead of silently failing or falling back to a shared key.
 */
if ( ! defined( 'CUSTOMGPT_API_BASE' ) ) {
	define( 'CUSTOMGPT_API_BASE', 'https://app.customgpt.ai/api/v1' );
}

/*
 * Update checker.
 *
 * Hooks this plugin into WordPress's normal "Update available" UI on
 * the Plugins screen, sourced from the GitHub repo below instead of
 * wordpress.org. To ship a new version to every site that has this
 * installed: bump the Version header above, commit, tag it
 * (`git tag vX.Y.Z && git push origin vX.Y.Z`), and push the branch.
 * No further action needed on any individual site - each one checks
 * the repo on its own schedule (roughly every 12 hours, or instantly
 * via "Check for updates" on the Plugins screen) and shows the update
 * like any other plugin.
 *
 * Works with a private repo too: create a GitHub personal access
 * token (classic token with the "repo" scope, or a fine-grained token
 * with read-only "Contents" access to just this repo) and set it
 * either under Settings -> CustomGPT Chat Widget, or as a
 * wp-config.php constant (takes precedence over the settings page):
 *   define( 'CUSTOMGPT_WIDGET_GITHUB_TOKEN', 'ghp_...' );
 * Leave it blank for a public repo - it isn't required in that case.
 */
if ( file_exists( __DIR__ . '/plugin-update-checker/plugin-update-checker.php' ) ) {
	require_once __DIR__ . '/plugin-update-checker/plugin-update-checker.php';
	$customgpt_widget_update_checker = YahnisElsts\PluginUpdateChecker\v5\PucFactory::buildUpdateChecker(
		'https://github.com/johnbadapt23/adapt_customgpt_plugin',
		__FILE__,
		'customgpt-chat-widget'
	);
	$customgpt_widget_update_checker->setBranch( 'main' );

	$customgpt_widget_github_token = defined( 'CUSTOMGPT_WIDGET_GITHUB_TOKEN' ) && '' !== CUSTOMGPT_WIDGET_GITHUB_TOKEN
		? CUSTOMGPT_WIDGET_GITHUB_TOKEN
		: get_option( 'customgpt_widget_github_token', '' );

	if ( ! empty( $customgpt_widget_github_token ) ) {
		$customgpt_widget_update_checker->setAuthentication( $customgpt_widget_github_token );
	}
}

/*
 * Fast proxy accelerator install/sync.
 *
 * includes/customgpt-fast-proxy.php (see that file for the full
 * explanation) needs to run at WordPress's "must-use plugins" bootstrap
 * stage to have any effect - a regular plugin, including this one,
 * loads far too late to intercept anything before the ~1.4s of other
 * plugin/theme loading it exists to skip. WordPress only auto-loads
 * files placed directly in wp-content/mu-plugins/ (no subfolders, no
 * activation mechanism of its own), so this plugin copies its own
 * fast-proxy file there itself.
 */
function customgpt_widget_fast_proxy_source_path() {
	return __DIR__ . '/includes/customgpt-fast-proxy.php';
}

function customgpt_widget_fast_proxy_target_path() {
	return WPMU_PLUGIN_DIR . '/customgpt-fast-proxy.php';
}

function customgpt_widget_install_fast_proxy() {
	$source = customgpt_widget_fast_proxy_source_path();
	if ( ! file_exists( $source ) ) {
		return;
	}
	if ( ! function_exists( 'wp_mkdir_p' ) ) {
		require_once ABSPATH . 'wp-admin/includes/file.php';
	}
	wp_mkdir_p( WPMU_PLUGIN_DIR );
	copy( $source, customgpt_widget_fast_proxy_target_path() );
}

function customgpt_widget_remove_fast_proxy() {
	$target = customgpt_widget_fast_proxy_target_path();
	if ( file_exists( $target ) ) {
		wp_delete_file( $target );
	}
}

register_activation_hook( __FILE__, 'customgpt_widget_install_fast_proxy' );
register_deactivation_hook( __FILE__, 'customgpt_widget_remove_fast_proxy' );

/*
 * Activation hooks only fire on an actual (de)activate click, never on a
 * version update pulled in via the update checker above - without this,
 * an already-installed copy in mu-plugins/ would keep running whatever
 * (possibly outdated, possibly buggy) logic it had at the moment it was
 * first installed, indefinitely, until someone happened to deactivate
 * and reactivate the plugin. Re-syncing whenever the source file is
 * newer than the installed copy (checked on admin_init - cheap, and
 * every admin-ajax.php request naturally triggers it as part of its own
 * normal bootstrap too, on any request the fast path itself doesn't
 * intercept) keeps the installed copy current automatically after every
 * update.
 */
function customgpt_widget_maybe_sync_fast_proxy() {
	$source = customgpt_widget_fast_proxy_source_path();
	if ( ! file_exists( $source ) ) {
		return;
	}
	$target = customgpt_widget_fast_proxy_target_path();
	if ( ! file_exists( $target ) || filemtime( $source ) > filemtime( $target ) ) {
		customgpt_widget_install_fast_proxy();
	}
}
add_action( 'admin_init', 'customgpt_widget_maybe_sync_fast_proxy' );

/**
 * The value to send to CustomGPT.ai as external_id for the current
 * request, so a logged-in WordPress user's conversations are
 * attributed to them individually once CRM Integration is turned on
 * for the agent (Settings -> CustomGPT Chat Widget -> Identify
 * Logged-In Users controls the mode below). A standalone function
 * rather than a class method specifically so theme code that embeds
 * CustomGPT.ai's own chat.js directly (window.__cgptConfig +
 * CustomGPT.init()) can call it too, instead of duplicating this
 * logic a second time and risking it drifting out of sync with the
 * setting on this plugin's own settings page. Only this function
 * decides the value - CustomGPT_Chat_Widget_Plugin::get_external_id()
 * below is a thin wrapper around it, used by this plugin's own proxy.
 * Anonymous visitors always get ''. Capped at 128 characters, matching
 * CustomGPT's own documented limit for this field.
 */
function customgpt_widget_get_external_id() {
	$external_id = '';

	if ( is_user_logged_in() ) {
		$mode         = get_option( 'customgpt_widget_external_id_mode', 'none' );
		$current_user = wp_get_current_user();

		if ( 'user_id' === $mode ) {
			$external_id = (string) $current_user->ID;
		} elseif ( 'user_email' === $mode ) {
			$external_id = (string) $current_user->user_email;
		}
	}

	// Lets a theme/plugin (or a developer's own code) supply a
	// different identifier without touching this file, e.g.:
	// add_filter( 'customgpt_widget_external_id', fn( $id ) => get_current_user_id() );
	$external_id = (string) apply_filters( 'customgpt_widget_external_id', $external_id );

	return substr( $external_id, 0, 128 );
}

/**
 * The effective CustomGPT project/agent ID - a wp-config.php
 * CUSTOMGPT_WIDGET_AGENT_ID constant (if set) always wins, otherwise
 * the value saved on Settings -> CustomGPT Chat Widget. A standalone
 * function for the same reason as customgpt_widget_get_external_id()
 * above: theme code embedding CustomGPT.ai's own chat.js directly
 * (window.__cgptConfig's p_id, or a floating-widget CustomGPT.init()
 * call) can read the SAME id this plugin's own [customgpt_chat]
 * shortcode uses, instead of a second, separately-maintained ID
 * hardcoded in the theme that can silently drift out of sync with
 * this one. Only this function decides the value -
 * CustomGPT_Chat_Widget_Plugin::get_agent_id() below is a thin
 * wrapper around it, used by this plugin's own shortcode/proxy.
 */
function customgpt_widget_get_agent_id() {
	if ( defined( 'CUSTOMGPT_WIDGET_AGENT_ID' ) && '' !== CUSTOMGPT_WIDGET_AGENT_ID ) {
		return CUSTOMGPT_WIDGET_AGENT_ID;
	}
	return get_option( 'customgpt_widget_agent_id', '' );
}

/**
 * Whether the current visitor is allowed to see the widget at all, per
 * the "Who Can See The Widget" setting (Settings -> CustomGPT Chat
 * Widget). A standalone function for the same reason as
 * customgpt_widget_get_external_id() above: theme code that embeds
 * CustomGPT.ai's own chat.js directly, outside this plugin's own
 * [customgpt_chat] shortcode, can call this too, instead of
 * duplicating (and risking drifting out of sync with) the role check
 * on this plugin's settings page. Only this function decides the
 * value - CustomGPT_Chat_Widget_Plugin::current_user_can_see_widget()
 * below is a thin wrapper around it, used by render_shortcode().
 * An empty "allowed roles" setting means "visible to everyone" (see
 * render_visible_roles_field()'s own description), not "visible to no
 * one", so a settings mistake can't silently take the widget down
 * site-wide with no visible explanation.
 */
function customgpt_widget_current_user_can_see_widget() {
	$allowed_roles = (array) get_option( 'customgpt_widget_visible_roles', array( 'agent_tester' ) );

	if ( empty( $allowed_roles ) ) {
		return true;
	}

	if ( ! is_user_logged_in() ) {
		return false;
	}

	$current_user = wp_get_current_user();

	foreach ( $allowed_roles as $role ) {
		if ( in_array( $role, (array) $current_user->roles, true ) ) {
			return true;
		}
	}

	return false;
}

final class CustomGPT_Chat_Widget_Plugin {

	private static $instance_count               = 0;
	private static $script_enqueued              = false;
	private static $active_class_wired           = false;
	private static $heading_patch_wired          = false;
	private static $terms_link_patch_wired       = false;
	private static $feedback_patch_wired         = false;
	private static $feedback_visibility_wired    = false;
	private static $table_responsive_style_wired = false;
	private static $hero_placeholder_style_wired = false;
	private static $beta_badge_style_wired       = false;
	private static $gated_preview_patch_wired    = false;
	// Whether every [customgpt_chat] instance seen on this page so far
	// is "embedded" mode. Only embedded mode has an SSR placeholder to
	// hang a "load the JS bundle on first interaction" trigger off of
	// (see enqueue_widget_script()/enqueue_active_class_behavior()) - if
	// even one "floating" instance shows up, the whole page's bundle
	// load falls back to happening immediately in wp_footer, same as
	// this plugin always did before lazy-loading existed, since a
	// floating widget has no hero screen to click on first.
	private static $lazy_load_eligible = true;

	public function __construct() {
		add_shortcode( 'customgpt_chat', array( $this, 'render_shortcode' ) );

		// Server-side proxy: browser never sees CUSTOMGPT_WIDGET_API_KEY.
		add_action( 'wp_ajax_customgpt_proxy', array( $this, 'handle_proxy' ) );
		add_action( 'wp_ajax_nopriv_customgpt_proxy', array( $this, 'handle_proxy' ) );

		// Separate, much smaller AJAX action just for the floating
		// widget's usage counter - see maybe_print_floating_widget_script()
		// and handle_record_floating_usage() for the full story on why
		// this exists as its own thing rather than reusing handle_proxy().
		// No _nopriv_ companion: record_chat_message() is a no-op for a
		// user id of 0 anyway (see its own comment), so there's nothing
		// useful for an anonymous visitor's call to do once it reaches
		// PHP - WordPress's default "0" response for an unregistered
		// nopriv action is a fine outcome for that case.
		add_action( 'wp_ajax_customgpt_record_floating_usage', array( $this, 'handle_record_floating_usage' ) );

		// Per-logged-in-user "messages sent" usage tracking - see
		// record_chat_message() and the Users-list column methods below.
		add_filter( 'manage_users_columns', array( $this, 'add_usage_column' ) );
		add_filter( 'manage_users_custom_column', array( $this, 'render_usage_column' ), 10, 3 );
		add_filter( 'manage_users_sortable_columns', array( $this, 'make_usage_column_sortable' ) );
		add_action( 'pre_get_users', array( $this, 'sort_users_by_usage' ) );

		add_action( 'admin_notices', array( $this, 'maybe_show_missing_dist_notice' ) );
		add_action( 'admin_notices', array( $this, 'maybe_show_missing_credentials_notice' ) );

		add_action( 'admin_menu', array( $this, 'register_settings_page' ) );
		add_action( 'admin_init', array( $this, 'register_settings' ) );

		// "Settings" link on the Plugins list row, next to Deactivate.
		add_filter( 'plugin_action_links_' . plugin_basename( __FILE__ ), array( $this, 'add_settings_action_link' ) );

		// LCP: start fetching the JS/CSS bundle the moment the browser
		// sees <head>, instead of waiting until it reaches wp_footer
		// (where the actual <script>/<link> tags still live - this only
		// front-loads the network request). Only relevant when the
		// widget is genuinely on this page, so it's gated on
		// has_shortcode() against the raw post content - see
		// maybe_print_resource_hints().
		add_action( 'wp_head', array( $this, 'maybe_print_resource_hints' ), 1 );

		// CustomGPT.ai's OWN officially-hosted floating chat-toggle
		// widget (cdn.customgpt.ai/js/chat.js + CustomGPT.init()) - a
		// completely separate integration from the [customgpt_chat]
		// shortcode above, which self-hosts this plugin's own widget
		// bundle and proxies every API call server-side so the API key
		// never reaches the browser. This one is the opposite: it's
		// CustomGPT's own client-side script, talking to their API
		// directly from the visitor's browser using a project ID
		// ("p_id") and a separate, publicly-exposable "p_key" - NOT the
		// server-side API key used everywhere else in this file, and
		// not a valid Authorization: Bearer credential for CustomGPT's
		// REST API (confirmed live - it 401s there). Before this, sites
		// embedded that <script> block directly in the theme with p_id/
		// p_key hardcoded as string literals, so switching projects
		// meant hand-editing theme code. This renders the identical
		// snippet from the Settings page's values instead, so it can be
		// changed in one place without touching the theme.
		add_action( 'wp_footer', array( $this, 'maybe_print_floating_widget_script' ) );
	}

	/**
	 * Effective agent ID: a wp-config.php constant (if a site owner set
	 * one) always wins over the settings-page value, so power users can
	 * still pin it outside the database. Falls back to the option saved
	 * via Settings -> CustomGPT Chat Widget, then '' if neither is set.
	 */
	private function get_agent_id() {
		return customgpt_widget_get_agent_id();
	}

	/**
	 * Effective API key - same precedence as get_agent_id() above.
	 * Only ever read server-side (handle_proxy(), fetch_agent_settings_cached()).
	 */
	private function get_api_key() {
		if ( defined( 'CUSTOMGPT_WIDGET_API_KEY' ) && '' !== CUSTOMGPT_WIDGET_API_KEY ) {
			return CUSTOMGPT_WIDGET_API_KEY;
		}
		return get_option( 'customgpt_widget_api_key', '' );
	}

	/**
	 * Whether to show the "BETA" badge next to the heading. Defaults to
	 * shown (true) so existing sites keep their current look until an
	 * admin explicitly turns it off. Affects both the SSR placeholder's
	 * own badge markup (.cgpt-ssr-badge, skipped entirely below when
	 * off) and the real widget bundle's badge (.cgpt-beta-badge, which
	 * is baked into the compiled JS - hidden via a CSS override instead
	 * of touching that bundle) so both stay in sync and there's no
	 * flash of the badge appearing/disappearing when React mounts.
	 */
	private function show_beta_badge() {
		return '0' !== get_option( 'customgpt_widget_show_beta_badge', '1' );
	}

	/**
	 * Hides the real (post-mount) widget's own BETA badge
	 * (.cgpt-beta-badge, baked into the compiled JS bundle) when the
	 * BETA Badge setting is off.
	 *
	 * Printed via wp_footer rather than inline inside
	 * render_hero_placeholder_html(), where this override used to
	 * live - that placeholder's entire contents get replaced outright
	 * once the real widget bundle mounts (see that method's own
	 * docblock), which silently deleted this exact <style> tag at the
	 * exact moment it needed to keep applying: the badge would be
	 * correctly hidden on the initial SSR paint, then pop back in the
	 * instant the real widget took over. wp_footer survives that
	 * swap - the same reason enqueue_feedback_visibility_style() and
	 * enqueue_heading_patch_behavior() print their own overrides there
	 * instead of inline in the placeholder.
	 *
	 * Called unconditionally from render_shortcode() (both embedded
	 * and floating mode) rather than only from the embedded-only
	 * placeholder branch, since the real widget bundle - and its
	 * baked-in badge - mounts in floating mode too.
	 */
	private function enqueue_beta_badge_override_style() {
		if ( $this->show_beta_badge() ) {
			return;
		}
		if ( self::$beta_badge_style_wired ) {
			return;
		}
		self::$beta_badge_style_wired = true;

		add_action(
			'wp_footer',
			function () {
				echo '<style>.cgpt-beta-badge{display:none!important}</style>';
			}
		);
	}

	/**
	 * Fixes "Preview file" 403ing on a citation whose matched local file
	 * sits under this site's permanently-blocked, membership-gated
	 * protected-reports folder (see GATED_UPLOADS_PATH_MARKER's own
	 * docblock for why proxy_citation_request() leaves that citation's
	 * "url" as the plain, un-wrapped blocked path rather than trying to
	 * rewrite it server-side).
	 *
	 * The compiled widget bundle's "Preview file" button calls
	 * window.open( citation.url, "_blank", "noopener,noreferrer" )
	 * directly (confirmed by grepping dist/widget/customgpt-widget.b16.min.js)
	 * - there's no hook into that click from outside the bundle, so this
	 * patches window.open() itself instead: when it's called with a URL
	 * containing the gated marker, it's intercepted and replaced with a
	 * short-lived signed preview URL, minted via the theme's own
	 * adapt_mint_preview_token AJAX action (functions.php) - which re-runs
	 * the site's real membership check in the visitor's own browser
	 * session (window.__adaptPreviewAuth, injected by the theme for
	 * logged-in users) and only returns a token when that check passes.
	 * Every other window.open() call (any URL not under the gated
	 * marker) passes straight through to the original, completely
	 * unaffected.
	 *
	 * A blank popup window is opened synchronously, before the async
	 * mint request even starts, and its location is only set once the
	 * signed URL comes back - some browsers' popup blockers only allow
	 * window.open() when it's a direct, synchronous result of a user
	 * gesture (a click), and by the time an async fetch() callback runs
	 * that's no longer true from the browser's point of view.
	 *
	 * PDFs are pointed at the signed URL directly (the browser's native
	 * viewer renders it inline); Office files (.pptx/.ppt/.docx/.doc)
	 * are wrapped in Microsoft's Office Online Viewer around the signed
	 * URL, exactly the way maybe_wrap_in_office_viewer() above already
	 * does for non-gated local files - this has to happen client-side,
	 * after minting, rather than being pre-wrapped server-side, since a
	 * wrapped link pointed at the still-blocked file 403s identically to
	 * an unwrapped one (confirmed live), and would also hide this
	 * marker string (URL-encoded inside the wrapper's own query string)
	 * from the indexOf() check below.
	 *
	 * No-ops entirely for a logged-out visitor, or any site that hasn't
	 * set up window.__adaptPreviewAuth - the original citation link is
	 * followed as-is (still 403s, same as before this existed) rather
	 * than throwing partway through a broken rewrite.
	 */
	private function enqueue_gated_preview_override_script() {
		if ( self::$gated_preview_patch_wired ) {
			return;
		}
		self::$gated_preview_patch_wired = true;

		add_action(
			'wp_footer',
			function () {
				?>
				<script nowprocket data-no-minify="1">
				( function () {
					var GATED_MARKER       = <?php echo wp_json_encode( self::GATED_UPLOADS_PATH_MARKER ); ?>;
					var OFFICE_EXTENSIONS  = [ 'pptx', 'ppt', 'docx', 'doc' ];
					var originalWindowOpen = window.open;

					function getExtension( url ) {
						try {
							var path = new URL( url, window.location.href ).pathname;
							var dot  = path.lastIndexOf( '.' );
							return -1 === dot ? '' : path.slice( dot + 1 ).toLowerCase();
						} catch ( e ) {
							return '';
						}
					}

					function mintPreviewUrl( fileUrl ) {
						var auth = window.__adaptPreviewAuth;
						if ( ! auth || ! auth.ajaxUrl || ! auth.nonce ) {
							return Promise.reject( new Error( 'You need to be logged in to preview this file.' ) );
						}
						return fetch( auth.ajaxUrl, {
							method: 'POST',
							headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
							body: new URLSearchParams( {
								action: 'adapt_mint_preview_token',
								nonce: auth.nonce,
								file_path: fileUrl,
							} ),
						} )
							.then( function ( res ) { return res.json(); } )
							.then( function ( json ) {
								if ( ! json || ! json.success ) {
									throw new Error( ( json && json.data && json.data.message ) || 'Unable to preview this file.' );
								}
								return json.data.url;
							} );
					}

					window.open = function ( url, target, features ) {
						if ( 'string' !== typeof url || -1 === url.indexOf( GATED_MARKER ) ) {
							return originalWindowOpen.call( window, url, target, features );
						}

						// Deliberately NOT passing the original features
						// through here - the widget calls window.open()
						// with "noopener,noreferrer", and per spec,
						// window.open() with "noopener" in its features
						// returns null to the CALLER too (that's the whole
						// point of noopener - no reference back at all).
						// Confirmed live: passing it straight through here
						// left `popup` permanently null, so the
						// `popup && ! popup.closed` guards below silently
						// skipped every redirect and the tab just sat on
						// about:blank forever, no matter what the mint
						// request did. This tab's own window.opener does
						// end up pointing back at this page as a result
						// (dropped only for this one, same-site redirect -
						// not a meaningful tabnabbing risk), which is the
						// trade-off for being able to navigate it once the
						// signed URL is minted.
						var popup = originalWindowOpen.call( window, 'about:blank', target );

						mintPreviewUrl( url )
							.then( function ( signedUrl ) {
								var ext      = getExtension( url );
								var finalUrl = ( -1 !== OFFICE_EXTENSIONS.indexOf( ext ) )
									? 'https://view.officeapps.live.com/op/view.aspx?src=' + encodeURIComponent( signedUrl )
									: signedUrl;
								if ( popup && ! popup.closed ) {
									popup.location = finalUrl;
								}
							} )
							.catch( function ( err ) {
								if ( popup && ! popup.closed ) {
									popup.close();
								}
								window.alert( err && err.message ? err.message : 'Unable to preview this file.' );
							} );

						return popup;
					};

					// The citation card's "View source" link is a plain
					// <a href="{citation.url}" target="_blank"> in the
					// compiled bundle, not a window.open() call, so the
					// override above never sees it and a gated URL 403s
					// when clicked. Catch those clicks (capture phase, so
					// before the browser follows the link) and send them
					// through the same signed-preview flow instead.
					function interceptGatedLink( e ) {
						if ( e.defaultPrevented || ( 'click' === e.type && 0 !== e.button ) || ( 'auxclick' === e.type && 1 !== e.button ) ) {
							return;
						}
						var link = e.target && e.target.closest ? e.target.closest( 'a[href]' ) : null;
						if ( ! link ) {
							return;
						}
						var href = link.getAttribute( 'href' ) || '';
						if ( -1 === href.indexOf( GATED_MARKER ) ) {
							return;
						}
						e.preventDefault();
						e.stopPropagation();
						window.open( link.href, '_blank' );
					}
					document.addEventListener( 'click', interceptGatedLink, true );
					document.addEventListener( 'auxclick', interceptGatedLink, true );
				} )();
				</script>
				<?php
			},
			20
		);
	}

	/**
	 * The colored brand word in the heading (defaults to "ADAPT",
	 * styled in the SSR placeholder via .cgpt-ssr-brand / in the real
	 * widget via an inline color style baked into the compiled JS).
	 */
	private function get_heading_brand() {
		$value = get_option( 'customgpt_widget_heading_brand', 'ADAPT' );
		return '' !== trim( (string) $value ) ? $value : 'ADAPT';
	}

	/**
	 * The plain-text remainder of the heading, right after the brand
	 * word (defaults to "Intelligence").
	 */
	private function get_heading_suffix() {
		$value = get_option( 'customgpt_widget_heading_suffix', 'Intelligence' );
		return '' !== trim( (string) $value ) ? $value : 'Intelligence';
	}

	/**
	 * Default for the plugin-side Terms of Service URL setting.
	 */
	const DEFAULT_TERMS_URL = 'https://adapt.com.au/content-usage-policy/';

	/**
	 * Plugin-side Terms of Service URL (Settings -> CustomGPT Chat
	 * Widget -> Terms of Service URL). Used because CustomGPT.ai's
	 * GET /projects/{id}/settings does not currently return the
	 * dashboard's Terms of Service field (Personalize -> Advanced),
	 * confirmed against the live response.
	 */
	private function get_terms_url_setting() {
		return trim( (string) get_option( 'customgpt_widget_terms_url', self::DEFAULT_TERMS_URL ) );
	}

	/**
	 * Effective URL for the "By using this agent, you agree to our Terms
	 * of Service." link under the chat input. The CustomGPT.ai dashboard
	 * value wins if the API ever starts returning it (detected
	 * automatically via fetch_agent_settings_cached()); until then the
	 * plugin setting above is used. '' leaves the compiled bundle's own
	 * hardcoded "/terms-of-service" link untouched.
	 */
	private function get_terms_url() {
		$agent_id = $this->get_agent_id();
		if ( '' !== (string) $agent_id ) {
			$settings = $this->fetch_agent_settings_cached( $agent_id );
			if ( is_array( $settings ) && ! empty( $settings['terms_url'] ) ) {
				return (string) $settings['terms_url'];
			}
		}
		return $this->get_terms_url_setting();
	}

	/**
	 * Collects every http(s) URL anywhere in a GET /projects/{id}/settings
	 * payload (nested arrays included), keyed by its dotted field path,
	 * e.g. array( 'terms_of_service' => 'https://...' ).
	 */
	private function collect_settings_urls( $data, $prefix = '', $depth = 0 ) {
		$found = array();
		if ( ! is_array( $data ) || $depth > 5 ) {
			return $found;
		}
		foreach ( $data as $key => $value ) {
			$path = '' === $prefix ? (string) $key : $prefix . '.' . $key;
			if ( is_array( $value ) ) {
				$found = array_merge( $found, $this->collect_settings_urls( $value, $path, $depth + 1 ) );
			} elseif ( is_string( $value ) && preg_match( '#^https?://#i', trim( $value ) ) ) {
				$found[ $path ] = trim( $value );
			}
		}
		return $found;
	}

	/**
	 * Finds the Terms of Service URL (dashboard: Personalize -> Advanced
	 * -> Terms of Service) in a raw GET /projects/{id}/settings payload.
	 * The field is not in CustomGPT.ai's published API reference, so
	 * rather than depend on one exact key name this takes the first URL
	 * whose field path mentions "terms" or "tos" ("policy" paths are
	 * skipped so a privacy policy URL is never picked up by mistake).
	 * The settings page shows which field matched, so it can be verified.
	 *
	 * Returns array( 'key' => ..., 'url' => ... ) or null.
	 */
	private function detect_terms_url_in_settings( $data ) {
		$best      = null;
		$best_rank = 99;
		foreach ( $this->collect_settings_urls( $data ) as $path => $url ) {
			$k = strtolower( $path );
			if ( false !== strpos( $k, 'terms' ) ) {
				$rank = 0;
			} elseif ( preg_match( '/(^|[_.])tos([_.]|$)/', $k ) ) {
				$rank = 1;
			} else {
				continue;
			}
			if ( $rank < $best_rank && '' !== esc_url_raw( $url ) ) {
				$best_rank = $rank;
				$best      = array(
					'key' => $path,
					'url' => esc_url_raw( $url ),
				);
			}
		}
		return $best;
	}

	/**
	 * Prepends a "Settings" link to this plugin's row on the Plugins
	 * list page, pointing at Settings -> CustomGPT Chat Widget.
	 */
	public function add_settings_action_link( $links ) {
		$settings_link = '<a href="' . esc_url( admin_url( 'options-general.php?page=customgpt-chat-widget' ) ) . '">Settings</a>';
		array_unshift( $links, $settings_link );
		return $links;
	}

	public function register_settings_page() {
		add_options_page(
			'CustomGPT Chat Widget',
			'CustomGPT Chat Widget',
			'manage_options',
			'customgpt-chat-widget',
			array( $this, 'render_settings_page' )
		);
	}

	public function register_settings() {
		register_setting(
			'customgpt_chat_widget_settings',
			'customgpt_widget_agent_id',
			array(
				'type'              => 'string',
				'sanitize_callback' => 'sanitize_text_field',
				'default'           => '',
			)
		);
		register_setting(
			'customgpt_chat_widget_settings',
			'customgpt_widget_api_key',
			array(
				'type'              => 'string',
				'sanitize_callback' => 'sanitize_text_field',
				'default'           => '',
			)
		);
		register_setting(
			'customgpt_chat_widget_settings',
			'customgpt_widget_floating_enabled',
			array(
				'type'              => 'string',
				'sanitize_callback' => array( $this, 'sanitize_checkbox' ),
				'default'           => '0',
			)
		);
		register_setting(
			'customgpt_chat_widget_settings',
			'customgpt_widget_floating_p_key',
			array(
				'type'              => 'string',
				'sanitize_callback' => 'sanitize_text_field',
				'default'           => '',
			)
		);
		register_setting(
			'customgpt_chat_widget_settings',
			'customgpt_widget_github_token',
			array(
				'type'              => 'string',
				'sanitize_callback' => 'sanitize_text_field',
				'default'           => '',
			)
		);
		register_setting(
			'customgpt_chat_widget_settings',
			'customgpt_widget_show_beta_badge',
			array(
				'type'              => 'string',
				'sanitize_callback' => array( $this, 'sanitize_checkbox' ),
				'default'           => '1',
			)
		);
		register_setting(
			'customgpt_chat_widget_settings',
			'customgpt_widget_heading_brand',
			array(
				'type'              => 'string',
				'sanitize_callback' => 'sanitize_text_field',
				'default'           => 'ADAPT',
			)
		);
		register_setting(
			'customgpt_chat_widget_settings',
			'customgpt_widget_heading_suffix',
			array(
				'type'              => 'string',
				'sanitize_callback' => 'sanitize_text_field',
				'default'           => 'Intelligence',
			)
		);
		register_setting(
			'customgpt_chat_widget_settings',
			'customgpt_widget_terms_url',
			array(
				'type'              => 'string',
				'sanitize_callback' => 'esc_url_raw',
				'default'           => self::DEFAULT_TERMS_URL,
			)
		);
		register_setting(
			'customgpt_chat_widget_settings',
			'customgpt_widget_fast_proxy_enabled',
			array(
				'type'              => 'string',
				'sanitize_callback' => array( $this, 'sanitize_checkbox' ),
				'default'           => '1',
			)
		);
		register_setting(
			'customgpt_chat_widget_settings',
			'customgpt_widget_external_id_mode',
			array(
				'type'              => 'string',
				'sanitize_callback' => array( $this, 'sanitize_external_id_mode' ),
				'default'           => 'none',
			)
		);
		register_setting(
			'customgpt_chat_widget_settings',
			'customgpt_widget_visible_roles',
			array(
				'type'              => 'array',
				'sanitize_callback' => array( $this, 'sanitize_visible_roles' ),
				'default'           => array( 'agent_tester' ),
			)
		);

		add_settings_section( 'customgpt_chat_widget_main', '', '__return_false', 'customgpt-chat-widget' );

		add_settings_field(
			'customgpt_widget_agent_id',
			'Agent ID',
			array( $this, 'render_agent_id_field' ),
			'customgpt-chat-widget',
			'customgpt_chat_widget_main'
		);
		add_settings_field(
			'customgpt_widget_api_key',
			'API Key',
			array( $this, 'render_api_key_field' ),
			'customgpt-chat-widget',
			'customgpt_chat_widget_main'
		);
		add_settings_field(
			'customgpt_widget_floating_enabled',
			'Floating Widget (cdn.customgpt.ai)',
			array( $this, 'render_floating_enabled_field' ),
			'customgpt-chat-widget',
			'customgpt_chat_widget_main'
		);
		add_settings_field(
			'customgpt_widget_floating_p_key',
			'Floating Widget Project Key (p_key)',
			array( $this, 'render_floating_p_key_field' ),
			'customgpt-chat-widget',
			'customgpt_chat_widget_main'
		);
		// Hidden from the settings page while this repo is public (not
		// needed - see README). The underlying option, wp-config.php
		// constant, and update-checker logic are all still fully intact
		// above; uncomment this block to bring the field back if the
		// repo ever goes private again.
		// add_settings_field(
		// 	'customgpt_widget_github_token',
		// 	'GitHub Token',
		// 	array( $this, 'render_github_token_field' ),
		// 	'customgpt-chat-widget',
		// 	'customgpt_chat_widget_main'
		// );
		add_settings_field(
			'customgpt_widget_show_beta_badge',
			'BETA Badge',
			array( $this, 'render_show_beta_badge_field' ),
			'customgpt-chat-widget',
			'customgpt_chat_widget_main'
		);
		add_settings_field(
			'customgpt_widget_heading_brand',
			'Heading Brand Text',
			array( $this, 'render_heading_brand_field' ),
			'customgpt-chat-widget',
			'customgpt_chat_widget_main'
		);
		add_settings_field(
			'customgpt_widget_heading_suffix',
			'Heading Suffix Text',
			array( $this, 'render_heading_suffix_field' ),
			'customgpt-chat-widget',
			'customgpt_chat_widget_main'
		);
		add_settings_field(
			'customgpt_widget_terms_url',
			'Terms of Service URL',
			array( $this, 'render_terms_url_field' ),
			'customgpt-chat-widget',
			'customgpt_chat_widget_main'
		);
		add_settings_field(
			'customgpt_widget_fast_proxy_enabled',
			'Fast Proxy (experimental)',
			array( $this, 'render_fast_proxy_enabled_field' ),
			'customgpt-chat-widget',
			'customgpt_chat_widget_main'
		);
		add_settings_field(
			'customgpt_widget_external_id_mode',
			'Identify Logged-In Users',
			array( $this, 'render_external_id_mode_field' ),
			'customgpt-chat-widget',
			'customgpt_chat_widget_main'
		);
		add_settings_field(
			'customgpt_widget_visible_roles',
			'Who Can See The Widget',
			array( $this, 'render_visible_roles_field' ),
			'customgpt-chat-widget',
			'customgpt_chat_widget_main'
		);
	}

	/**
	 * Accepts only role slugs (letters, digits, underscore, hyphen -
	 * matches sanitize_key()'s own definition of a valid slug), drops
	 * anything else silently (a stale/tampered POST, an empty string
	 * from an unchecked box that still posted). An empty result after
	 * sanitizing is valid and meaningful - see
	 * current_user_can_see_widget() - so this never forces a default
	 * back in here; only the very first, never-saved state falls back
	 * to the register_setting() default above.
	 */
	public function sanitize_visible_roles( $value ) {
		if ( ! is_array( $value ) ) {
			return array();
		}
		$roles = array_map( 'sanitize_key', $value );
		$roles = array_filter( $roles );
		return array_values( array_unique( $roles ) );
	}

	/**
	 * Only these three values are ever legitimate - anything else
	 * (a stale/tampered POST) silently falls back to 'none' rather
	 * than being saved as-is.
	 */
	public function sanitize_external_id_mode( $value ) {
		$allowed = array( 'none', 'user_id', 'user_email' );
		return in_array( $value, $allowed, true ) ? $value : 'none';
	}

	/**
	 * Checkbox values are only present in $_POST when checked, so a
	 * matching hidden "0" field (see render_show_beta_badge_field())
	 * guarantees this always receives an explicit '1' or '0' rather
	 * than sometimes being skipped entirely on save.
	 */
	public function sanitize_checkbox( $value ) {
		return '1' === (string) $value ? '1' : '0';
	}

	public function render_agent_id_field() {
		$locked = defined( 'CUSTOMGPT_WIDGET_AGENT_ID' ) && '' !== CUSTOMGPT_WIDGET_AGENT_ID;
		$value  = $locked ? CUSTOMGPT_WIDGET_AGENT_ID : get_option( 'customgpt_widget_agent_id', '' );
		printf(
			'<input type="text" name="customgpt_widget_agent_id" value="%s" class="regular-text" placeholder="e.g. 98865" %s />',
			esc_attr( $value ),
			$locked ? 'disabled' : ''
		);
		if ( $locked ) {
			echo '<p class="description">Locked by a CUSTOMGPT_WIDGET_AGENT_ID constant in wp-config.php. Remove it there to manage this from here instead.</p>';
		} else {
			echo '<p class="description">The project/agent ID from your CustomGPT dashboard URL.</p>';
		}
	}

	public function render_api_key_field() {
		$locked = defined( 'CUSTOMGPT_WIDGET_API_KEY' ) && '' !== CUSTOMGPT_WIDGET_API_KEY;
		$value  = $locked ? CUSTOMGPT_WIDGET_API_KEY : get_option( 'customgpt_widget_api_key', '' );
		printf(
			'<input type="password" name="customgpt_widget_api_key" value="%s" class="regular-text" autocomplete="new-password" %s />',
			esc_attr( $value ),
			$locked ? 'disabled' : ''
		);
		if ( $locked ) {
			echo '<p class="description">Locked by a CUSTOMGPT_WIDGET_API_KEY constant in wp-config.php. Remove it there to manage this from here instead.</p>';
		} else {
			echo '<p class="description">Find this under API Keys in your CustomGPT dashboard. Only ever used server-side - never sent to the browser.</p>';
		}
	}

	/**
	 * Master on/off switch for the separate CustomGPT.ai-hosted floating
	 * widget below (maybe_print_floating_widget_script()). Off by
	 * default so installing/updating this plugin never makes a second
	 * chat bubble suddenly appear on a site that didn't have one before
	 * - a site owner has to deliberately turn this on and fill in the
	 * two fields below it.
	 */
	public function render_floating_enabled_field() {
		?>
		<label>
			<input type="hidden" name="customgpt_widget_floating_enabled" value="0" />
			<input type="checkbox" name="customgpt_widget_floating_enabled" value="1" <?php checked( '1' === get_option( 'customgpt_widget_floating_enabled', '0' ) ); ?> />
			Print CustomGPT.ai's own floating chat-toggle widget (cdn.customgpt.ai/js/chat.js) site-wide
		</label>
		<p class="description">
			A completely separate integration from the [customgpt_chat] shortcode above - this is
			CustomGPT's own officially-hosted widget script, loaded and run directly in the visitor's
			browser, rather than this plugin's self-hosted bundle proxied through WordPress. Uses the
			same Agent ID field above as its project ID, plus the Project Key field below - only takes
			effect once both are filled in, and still respects the "Who Can See The Widget" setting
			further down this page.
		</p>
		<?php
	}

	public function render_floating_p_key_field() {
		printf(
			'<input type="password" name="customgpt_widget_floating_p_key" value="%s" class="regular-text" autocomplete="new-password" />',
			esc_attr( get_option( 'customgpt_widget_floating_p_key', '' ) )
		);
		echo '<p class="description">The <code>p_key</code> CustomGPT.init() expects, paired with the Agent ID field above - find it alongside that same ID on the project\'s Deploy tab in your CustomGPT dashboard. This is NOT the server-side API Key field above - it is designed to be exposed in the browser, which is exactly what this does (the floating widget talks to CustomGPT directly from the visitor\'s browser, unlike the proxied shortcode widget).</p>';
	}

	public function render_github_token_field() {
		$locked = defined( 'CUSTOMGPT_WIDGET_GITHUB_TOKEN' ) && '' !== CUSTOMGPT_WIDGET_GITHUB_TOKEN;
		$value  = $locked ? CUSTOMGPT_WIDGET_GITHUB_TOKEN : get_option( 'customgpt_widget_github_token', '' );
		printf(
			'<input type="password" name="customgpt_widget_github_token" value="%s" class="regular-text" autocomplete="new-password" %s />',
			esc_attr( $value ),
			$locked ? 'disabled' : ''
		);
		if ( $locked ) {
			echo '<p class="description">Locked by a CUSTOMGPT_WIDGET_GITHUB_TOKEN constant in wp-config.php. Remove it there to manage this from here instead.</p>';
		} else {
			echo '<p class="description">Only needed if the plugin\'s GitHub repo is private. A personal access token with read-only access to that repo\'s contents - leave blank for a public repo.</p>';
		}
	}

	public function render_fast_proxy_enabled_field() {
		$installed = file_exists( customgpt_widget_fast_proxy_target_path() );
		?>
		<label>
			<input type="hidden" name="customgpt_widget_fast_proxy_enabled" value="0" />
			<input type="checkbox" name="customgpt_widget_fast_proxy_enabled" value="1" <?php checked( '0' !== get_option( 'customgpt_widget_fast_proxy_enabled', '1' ) ); ?> />
			Speed up sending messages by bypassing WordPress's normal plugin/theme loading for just those two requests
		</label>
		<p class="description">
			Skips roughly a second of WordPress's own overhead on every message sent through the chat (measured live on this site), by handling just the "create conversation" and "send message" requests from a file that runs before other plugins load, instead of the normal admin-ajax.php path. Everything else (settings, citations, all other functionality) is completely unaffected either way.
			<?php if ( $installed ) : ?>
				Currently <strong>installed</strong> at <code>wp-content/mu-plugins/customgpt-fast-proxy.php</code>.
			<?php else : ?>
				Not currently installed - deactivating and reactivating this plugin (or an update, since this reinstalls itself automatically) will install it.
			<?php endif; ?>
			Uncheck this at any time to fall back to the normal path with zero other changes - safe to toggle freely.
		</p>
		<?php
	}

	public function render_external_id_mode_field() {
		$mode = get_option( 'customgpt_widget_external_id_mode', 'none' );
		?>
		<select name="customgpt_widget_external_id_mode">
			<option value="none" <?php selected( $mode, 'none' ); ?>>Don't identify users</option>
			<option value="user_id" <?php selected( $mode, 'user_id' ); ?>>WordPress User ID</option>
			<option value="user_email" <?php selected( $mode, 'user_email' ); ?>>WordPress User Email</option>
		</select>
		<p class="description">
			When a visitor is logged into WordPress, send their ID or email to CustomGPT.ai as an
			<code>external_id</code> on each message they send, so their conversations are attributed
			to them individually in your CustomGPT dashboard instead of showing up anonymously. This
			also requires <strong>CRM Integration</strong> to be turned on for this agent under
			Deploy &rarr; (deployment method) &rarr; Settings in your CustomGPT.ai dashboard - this
			setting alone does nothing until that's enabled there too. Once both are on, per-user
			conversation history shows up under Analytics &rarr; Reporting and Ask Me Anything &rarr;
			Export Conversations in CustomGPT. Anonymous (not logged in) visitors are never sent an
			external_id. Developers can override the value sent with the
			<code>customgpt_widget_external_id</code> filter.
		</p>
		<?php
	}

	public function render_visible_roles_field() {
		$selected   = (array) get_option( 'customgpt_widget_visible_roles', array( 'agent_tester' ) );
		$role_names = function_exists( 'wp_roles' ) ? wp_roles()->get_names() : array();
		// Always offer "agent_tester" even if it isn't (or isn't yet) a
		// formally registered WordPress role on this site - a role only
		// needs to appear on a user's own account to match here (see
		// current_user_can_see_widget()), not to be registered, and
		// it's this setting's own default, so it should always be
		// checkable regardless.
		if ( ! isset( $role_names['agent_tester'] ) ) {
			$role_names = array( 'agent_tester' => 'agent_tester' ) + $role_names;
		}
		?>
		<?php
		// Ensures "customgpt_widget_visible_roles" is always present in
		// $_POST, even with every box unchecked - the WordPress Settings
		// API (options.php) only calls update_option() for a registered
		// setting whose field name actually appears in the submitted
		// form data, so without this, unchecking every box would leave
		// the OLD saved value in place rather than actually saving an
		// empty selection. sanitize_visible_roles() strips this blank
		// placeholder value back out, so a real empty array is what
		// ends up saved when nothing else is checked.
		?>
		<input type="hidden" name="customgpt_widget_visible_roles[]" value="" />
		<?php foreach ( $role_names as $role_slug => $role_label ) : ?>
			<label style="display:block;margin-bottom:4px;">
				<input type="checkbox" name="customgpt_widget_visible_roles[]" value="<?php echo esc_attr( $role_slug ); ?>" <?php checked( in_array( $role_slug, $selected, true ) ); ?> />
				<?php echo esc_html( translate_user_role( $role_label ) ); ?>
			</label>
		<?php endforeach; ?>
		<p class="description">
			Only WordPress users with at least one of the checked roles will see the <code>[customgpt_chat]</code>
			widget anywhere it's placed - everyone else, including logged-out visitors, gets nothing rendered in
			its place (no error, no placeholder). Defaults to just <strong>agent_tester</strong> so the widget
			stays limited to testing while it's still being worked on. Leaving every box unchecked shows the
			widget to <strong>everyone</strong>, the same as if this setting didn't exist - it never hides the
			widget from anyone on its own.
		</p>
		<?php
	}

	/**
	 * Whether the currently-logged-in visitor is allowed to see the
	 * widget at all, per the "Who Can See The Widget" setting above.
	 * Checked once, right at the top of render_shortcode(), before any
	 * of the rest of that method runs - a visitor without an allowed
	 * role gets an empty string back from the shortcode, as if it were
	 * never placed on the page at all.
	 */
	private function current_user_can_see_widget() {
		return customgpt_widget_current_user_can_see_widget();
	}

	public function render_show_beta_badge_field() {
		?>
		<label>
			<input type="hidden" name="customgpt_widget_show_beta_badge" value="0" />
			<input type="checkbox" name="customgpt_widget_show_beta_badge" value="1" <?php checked( $this->show_beta_badge() ); ?> />
			Show the "BETA" badge next to the widget heading
		</label>
		<p class="description">Unchecking this hides the badge both before and after the widget loads.</p>
		<?php
	}

	public function render_heading_brand_field() {
		printf(
			'<input type="text" name="customgpt_widget_heading_brand" value="%s" class="regular-text" placeholder="ADAPT" />',
			esc_attr( get_option( 'customgpt_widget_heading_brand', 'ADAPT' ) )
		);
		echo '<p class="description">The colored word at the start of the heading. Defaults to "ADAPT".</p>';
	}

	public function render_heading_suffix_field() {
		printf(
			'<input type="text" name="customgpt_widget_heading_suffix" value="%s" class="regular-text" placeholder="Intelligence" />',
			esc_attr( get_option( 'customgpt_widget_heading_suffix', 'Intelligence' ) )
		);
		echo '<p class="description">The rest of the heading, right after the brand word. Defaults to "Intelligence". Together they read, e.g., "ADAPT Intelligence".</p>';
	}

	public function render_terms_url_field() {
		printf(
			'<input type="url" name="customgpt_widget_terms_url" value="%1$s" class="regular-text" placeholder="%2$s" />',
			esc_attr( $this->get_terms_url_setting() ),
			esc_attr( self::DEFAULT_TERMS_URL )
		);
		echo '<p class="description">Where the "By using this agent, you agree to our Terms of Service." link under the chat input points. Set here because the CustomGPT.ai API does not currently return the dashboard\'s Terms of Service setting. If it ever does, the dashboard value is used automatically instead.</p>';

		$agent_id = $this->get_agent_id();
		$settings = '' !== (string) $agent_id ? $this->fetch_agent_settings_cached( $agent_id ) : null;
		if ( is_array( $settings ) && ! empty( $settings['terms_url'] ) ) {
			printf(
				'<p class="description"><strong>Currently using the CustomGPT.ai dashboard value:</strong> <a href="%1$s" target="_blank" rel="noopener noreferrer">%2$s</a> (API field <code>%3$s</code>). The URL above is ignored while this is set.</p>',
				esc_url( $settings['terms_url'] ),
				esc_html( $settings['terms_url'] ),
				esc_html( isset( $settings['terms_url_key'] ) ? $settings['terms_url_key'] : '' )
			);
		}
	}

	public function render_settings_page() {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}
		?>
		<div class="wrap">
			<h1>CustomGPT Chat Widget</h1>
			<p>Configure the credentials used by the <code>[customgpt_chat]</code> shortcode. These are saved to this site's database and are never included in the plugin's git repo.</p>
			<form method="post" action="options.php">
				<?php
				settings_fields( 'customgpt_chat_widget_settings' );
				do_settings_sections( 'customgpt-chat-widget' );
				submit_button();
				?>
			</form>
		</div>
		<?php
	}

	public function maybe_show_missing_credentials_notice() {
		if ( '' !== $this->get_agent_id() && '' !== $this->get_api_key() ) {
			return;
		}
		?>
		<div class="notice notice-warning">
			<p>
				<strong>CustomGPT Chat Widget:</strong>
				Agent ID and/or API key are not configured, so <code>[customgpt_chat]</code> won't render anything on the front end.
				<a href="<?php echo esc_url( admin_url( 'options-general.php?page=customgpt-chat-widget' ) ); ?>">Set them here</a>.
			</p>
		</div>
		<?php
	}

	/**
	 * True if the current request's post content contains the shortcode.
	 * wp_head runs before the shortcode itself is ever processed (that
	 * happens later, inline with the_content()), so this is the only
	 * reliable way to know from wp_head whether preloading is worth it.
	 * Won't catch the shortcode if it's injected via a widget/template
	 * rather than post content - preloading simply won't fire in that
	 * case, same as if the plugin weren't optimized for it at all.
	 */
	private function page_has_shortcode() {
		global $post;
		return $post instanceof WP_Post && has_shortcode( $post->post_content, 'customgpt_chat' );
	}

	/**
	 * Preloads the three largest, always-required assets (vendors
	 * bundle, main widget bundle, stylesheet) so the browser starts
	 * downloading them immediately rather than discovering them only
	 * once it reaches the wp_footer <script> tags. Doesn't preload the
	 * *.chunk.js files - there can be over a dozen of them and most
	 * exist for the rarely-used voice feature, so preloading all of
	 * them would compete for bandwidth with these three higher-value
	 * requests instead of helping.
	 */
	public function maybe_print_resource_hints() {
		if ( ! $this->page_has_shortcode() ) {
			return;
		}
		if ( ! file_exists( $this->widget_js_path() ) ) {
			return;
		}

		if ( file_exists( $this->vendors_js_path() ) ) {
			printf(
				'<link rel="preload" as="script" fetchpriority="high" href="%s" />' . "\n",
				esc_url( $this->vendors_js_url() )
			);
		}
		printf(
			'<link rel="preload" as="script" fetchpriority="high" href="%s" />' . "\n",
			esc_url( $this->widget_js_url() )
		);
		if ( file_exists( $this->widget_css_path() ) ) {
			printf(
				'<link rel="preload" as="style" href="%s" />' . "\n",
				esc_url( $this->widget_css_url() )
			);
		}
	}

	/**
	 * Prints CustomGPT.ai's own officially-hosted floating chat-toggle
	 * widget script - the <script src="https://cdn.customgpt.ai/js/chat.js">
	 * + CustomGPT.init({ p_id, p_key }) snippet from their embed
	 * instructions - the project ID comes from the same Agent ID field
	 * this plugin's own [customgpt_chat] shortcode already uses, and
	 * the key from its own Project Key field, instead of two hardcoded
	 * string literals baked into the theme. Site-wide (hooked to
	 * wp_footer in the constructor), not tied to the [customgpt_chat]
	 * shortcode in any way - a completely separate integration, see
	 * the constructor's comment on that hook for why. No-ops entirely
	 * unless explicitly turned on AND both values are filled in, so
	 * updating this plugin can never make a second, unconfigured chat
	 * bubble appear on a site that wasn't already using this feature.
	 *
	 * p_key is deliberately printed here even though it's visible in the
	 * page's HTML source - that's how CustomGPT's own embed snippet
	 * works (this is their client-side widget talking to their API
	 * directly from the browser), and it is NOT the same credential as
	 * this plugin's own server-side API Key field, which never reaches
	 * the browser. Don't confuse the two or assume this one needs the
	 * same secrecy - see render_floating_p_key_field()'s description.
	 *
	 * Also wires up this widget's usage counter - see
	 * handle_record_floating_usage()'s own docblock for the full story
	 * on why this works differently (and less precisely) than the
	 * self-hosted shortcode widget's count. Short version: this
	 * widget's iframe (app.customgpt.ai) posts a window message with
	 * action "update-conversation-session-id" once per conversation -
	 * confirmed live (researchstaging1, 2026-11-13) that it does NOT
	 * repeat on later messages within the same conversation, so that's
	 * the only hook available. The inline script below listens for it
	 * and pings handle_record_floating_usage() to increment the count.
	 */
	public function maybe_print_floating_widget_script() {
		if ( '1' !== get_option( 'customgpt_widget_floating_enabled', '0' ) ) {
			return;
		}
		if ( ! $this->current_user_can_see_widget() ) {
			return;
		}

		$p_id  = trim( (string) $this->get_agent_id() );
		$p_key = trim( (string) get_option( 'customgpt_widget_floating_p_key', '' ) );
		if ( '' === $p_id || '' === $p_key ) {
			return;
		}

		// wp_json_encode() rather than hand-built string concatenation -
		// produces a safe, correctly-quoted/escaped JS object literal no
		// matter what characters end up in either value.
		$config_json = wp_json_encode(
			array(
				'p_id'  => $p_id,
				'p_key' => $p_key,
			)
		);

		// Everything the usage-tracking listener below needs to make
		// its own fire-and-forget admin-ajax.php call, bundled the same
		// safe way as $config_json above.
		$usage_tracking_json = wp_json_encode(
			array(
				'ajaxUrl' => admin_url( 'admin-ajax.php' ),
				'nonce'   => wp_create_nonce( 'customgpt_floating_usage' ),
			)
		);
		?>
		<script defer src="https://cdn.customgpt.ai/js/chat.js"></script>
		<script defer>
		( function () {
			function init() {
				CustomGPT.init( <?php echo $config_json; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- wp_json_encode() output, a safe JS object literal. ?> );
			}
			document.readyState === 'complete' ? init() : window.addEventListener( 'load', init );

			// Usage tracking - see this method's own docblock for why
			// "a new conversation started" (not "a message was sent")
			// is the only signal this widget exposes, and why it's
			// still being folded into the same usage number as the
			// self-hosted widget's per-message count regardless.
			var usageTracking = <?php echo $usage_tracking_json; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- wp_json_encode() output, a safe JS object literal. ?>;
			window.addEventListener( 'message', function ( event ) {
				if ( event.origin !== 'https://app.customgpt.ai' ) {
					return;
				}
				var data = event.data;
				if ( ! data || 'update-conversation-session-id' !== data.action ) {
					return;
				}
				var body = new FormData();
				body.append( 'action', 'customgpt_record_floating_usage' );
				body.append( 'nonce', usageTracking.nonce );
				// keepalive so this still goes out even if the visitor
				// navigates away immediately after starting a chat.
				fetch( usageTracking.ajaxUrl, { method: 'POST', body: body, credentials: 'same-origin', keepalive: true } );
			} );
		} )();
		</script>
		<?php
	}

	/**
	 * Absolute filesystem path to the self-hosted widget bundle.
	 * You build this by running, in a clone of
	 * github.com/Poll-The-People/customgpt-starter-kit:
	 *   npm install
	 *   npm run build:widget
	 * then copying the resulting dist/widget/ folder here so it sits
	 * at customgpt-chat-widget/dist/widget/customgpt-widget.b16.min.js
	 * (customgpt-widget.js, vendors.js, and customgpt-widget.css must
	 * all stay in that same folder together — the JS loads the others
	 * relative to its own URL at runtime).
	 */
	private function widget_js_path() {
		return plugin_dir_path( __FILE__ ) . 'dist/widget/customgpt-widget.b16.min.js';
	}

	private function vendors_js_path() {
		return plugin_dir_path( __FILE__ ) . 'dist/widget/vendors.b16.min.js';
	}

	private function widget_css_path() {
		return plugin_dir_path( __FILE__ ) . 'dist/widget/customgpt-widget.b16.min.css';
	}

	/**
	 * Appends a `?ver=<file mtime>` cache-busting query string to an
	 * asset URL. The dist/widget/*.js and *.css files are served with a
	 * far-future Cache-Control (max-age=31536000, i.e. one year) by the
	 * hosting/CDN layer, and their filenames never change between
	 * builds - so without this, browsers (and any CDN edge cache in
	 * front of the site) will keep serving a stale, pre-update copy
	 * indefinitely after every `npm run build:widget` + re-upload,
	 * until someone manually hard-refreshes or purges cache. Changing
	 * the URL itself on every file change is the standard fix (this is
	 * exactly what wp_enqueue_script()'s own $ver argument normally
	 * does - we're doing it by hand here because these tags are printed
	 * directly rather than going through wp_enqueue_script()).
	 */
	private function versioned_url( $url, $path ) {
		$mtime = file_exists( $path ) ? filemtime( $path ) : time();
		return add_query_arg( 'ver', $mtime, $url );
	}

	private function widget_js_url() {
		return $this->versioned_url( plugins_url( 'dist/widget/customgpt-widget.b16.min.js', __FILE__ ), $this->widget_js_path() );
	}

	private function vendors_js_url() {
		return $this->versioned_url( plugins_url( 'dist/widget/vendors.b16.min.js', __FILE__ ), $this->vendors_js_path() );
	}

	private function widget_css_url() {
		return $this->versioned_url( plugins_url( 'dist/widget/customgpt-widget.b16.min.css', __FILE__ ), $this->widget_css_path() );
	}

	public function maybe_show_missing_dist_notice() {
		if ( file_exists( $this->widget_js_path() ) ) {
			return;
		}
		?>
		<div class="notice notice-warning">
			<p>
				<strong>CustomGPT Chat Widget:</strong>
				<?php echo esc_html( 'dist/widget/customgpt-widget.b16.min.js not found. Build the widget (npm run build:widget in the customgpt-starter-kit repo) and copy dist/widget/ into this plugin\'s folder, next to this file, before the [customgpt_chat] shortcode will render anything.' ); ?>
			</p>
		</div>
		<?php
	}

	/**
	 * Server-side fetch of GET /projects/{id}/settings, cached in a
	 * transient for 5 minutes so this only means an extra CustomGPT API
	 * round trip once every 5 minutes site-wide (shared across all
	 * visitors), not on every single page load.
	 *
	 * Originally the SSR placeholder below just printed hardcoded
	 * fallback copy, on the theory that fetching real settings
	 * server-side would add latency and work against LCP. In practice
	 * the client-side widget was ALREADY doing this exact fetch itself
	 * after mount (confirmed via the network panel: a real GET to
	 * .../settings before the example-question pills fill in) - so that
	 * round trip was happening regardless, just late enough to be
	 * visible as empty/skeleton pills. Caching it server-side and
	 * reusing the result removes the visible wait rather than just
	 * relocating it.
	 *
	 * A failed/slow fetch is cached too (briefly), so a down or slow
	 * CustomGPT API can't add multi-second latency to every page load
	 * until it recovers - callers get null back and fall back to the
	 * hardcoded copy, same as before this existed.
	 */
	private function fetch_agent_settings_cached( $agent_id ) {
		// "v2": cached copies written before the Terms of Service lookup
		// existed lack its fields, so they are ignored rather than served
		// for up to 5 more minutes after an update.
		$cache_key = 'customgpt_widget_settings_v2_' . $agent_id;
		$cached    = get_transient( $cache_key );
		if ( false !== $cached ) {
			return $cached ? $cached : null;
		}

		$api_key = $this->get_api_key();
		if ( empty( $api_key ) ) {
			return null;
		}

		$response = wp_remote_get(
			CUSTOMGPT_API_BASE . '/projects/' . rawurlencode( (string) $agent_id ) . '/settings',
			array(
				'headers' => array(
					'Authorization' => 'Bearer ' . $api_key,
					'Accept'        => 'application/json',
				),
				'timeout' => 3,
			)
		);

		if ( is_wp_error( $response ) || 200 !== wp_remote_retrieve_response_code( $response ) ) {
			set_transient( $cache_key, array(), MINUTE_IN_SECONDS );
			return null;
		}

		$raw_body = wp_remote_retrieve_body( $response );

		// The widget bundle hits this exact same GET /projects/{id}/settings
		// endpoint a SECOND time on its own, via the generic proxy
		// (handle_proxy() -> proxy_settings_request()), for its chat-
		// initialization flow - a separate code path from the hero-display
		// prefetch this function exists for, needing the full raw response
		// rather than just the 3 fields cached below. Since this function
		// already runs on every page load (well before any visitor could
		// possibly click fast enough to beat it), priming that other
		// cache here means the widget's own settings fetch is very likely
		// already warm by the time anyone clicks - turning what would be
		// another ~1+ second round trip (on top of WordPress's own
		// admin-ajax bootstrap cost) into a near-instant cache hit,
		// without needing to touch the compiled bundle at all.
		set_transient( 'customgpt_widget_raw_settings_' . $agent_id, array( 'body' => $raw_body ), 5 * MINUTE_IN_SECONDS );

		$body = json_decode( $raw_body, true );
		$data = isset( $body['data'] ) && is_array( $body['data'] ) ? $body['data'] : $body;

		if ( ! is_array( $data ) ) {
			set_transient( $cache_key, array(), MINUTE_IN_SECONDS );
			return null;
		}

		$settings = array(
			'example_questions'        => isset( $data['example_questions'] ) && is_array( $data['example_questions'] )
				? array_values( array_slice( $data['example_questions'], 0, 3 ) )
				: array(),
			'default_prompt'           => isset( $data['default_prompt'] ) ? (string) $data['default_prompt'] : '',
			'try_asking_questions_msg' => isset( $data['try_asking_questions_msg'] ) ? (string) $data['try_asking_questions_msg'] : '',
		);

		$terms = $this->detect_terms_url_in_settings( $data );

		// The settings endpoint does not currently return the dashboard's
		// Terms of Service field, so also check the agent's own record
		// (GET /projects/{id}) in case it is exposed there. Same short
		// timeout; the result is cached with everything else below, so
		// this is at most one extra request per 5 minutes site-wide.
		if ( ! $terms ) {
			$project_response = wp_remote_get(
				CUSTOMGPT_API_BASE . '/projects/' . rawurlencode( (string) $agent_id ),
				array(
					'headers' => array(
						'Authorization' => 'Bearer ' . $api_key,
						'Accept'        => 'application/json',
					),
					'timeout' => 3,
				)
			);
			if ( ! is_wp_error( $project_response ) && 200 === wp_remote_retrieve_response_code( $project_response ) ) {
				$project_body = json_decode( wp_remote_retrieve_body( $project_response ), true );
				$project_data = isset( $project_body['data'] ) && is_array( $project_body['data'] ) ? $project_body['data'] : $project_body;
				$terms        = $this->detect_terms_url_in_settings( $project_data );
				if ( $terms ) {
					$terms['key'] = 'GET /projects/{id}: ' . $terms['key'];
				}
			}
		}

		$settings['terms_url']     = $terms ? $terms['url'] : '';
		$settings['terms_url_key'] = $terms ? $terms['key'] : '';
		// Field names only (never values), shown on the settings page to
		// help identify the right field if detection ever misses.
		$settings['url_keys']    = array_keys( $this->collect_settings_urls( $data ) );
		$settings['field_names'] = array_map( 'strval', array_keys( $data ) );

		set_transient( $cache_key, $settings, 5 * MINUTE_IN_SECONDS );
		return $settings;
	}

	/**
	 * Static HTML (+ inline critical CSS, printed once) matching the
	 * widget's own initial hero screen - heading, tagline, input shell,
	 * three prompt pills. Printed directly inside the shortcode's
	 * container div, so it paints as part of the page's initial HTML
	 * instead of waiting on the ~2MB JS bundle to download, execute,
	 * and mount React. This IS the actual LCP fix: the preload hints in
	 * maybe_print_resource_hints() only make the bundle arrive sooner,
	 * they don't remove the dependency on it.
	 *
	 * $settings is whatever fetch_agent_settings_cached() returned (or
	 * null on a cache miss/failed fetch) - when real example questions
	 * are available they're printed as real text instead of the empty
	 * pulsing skeleton pills, and the tagline/placeholder use the
	 * agent's actual current dashboard copy instead of hardcoded
	 * fallback strings.
	 *
	 * React replaces this element's contents outright once it mounts
	 * (no hydration/reconciliation against it). Also prints a small
	 * inline script setting window.__cgpt_prefetched_settings, which a
	 * matching patch in the widget bundle checks before making its own
	 * settings fetch - when this data is already here, it skips that
	 * fetch (and the skeleton-pill state) entirely instead of the
	 * placeholder's real content being replaced by a skeleton flash
	 * while React re-fetches the same thing.
	 */
	private function render_hero_placeholder_html( $atts, $settings ) {
		ob_start();

		if ( ! self::$hero_placeholder_style_wired ) {
			self::$hero_placeholder_style_wired = true;
			?>
			<style>
				.cgpt-ssr-hero{font-family:"Helvetica Neue",Helvetica,Arial,sans-serif;padding:40px;box-sizing:border-box}
				.cgpt-ssr-hero *{box-sizing:border-box}
				.cgpt-ssr-hero-inner{text-align:center}
				.cgpt-ssr-title{font-weight:400;font-size:48px;color:#171717;margin:0 0 4px;letter-spacing:-1.2px;line-height:60px;display:inline-block;position:relative}
				.cgpt-ssr-badge{position:absolute;top:0;right:0;transform:translate(15%,calc(-100% - 2px));background:#000;color:#fff;font-size:11px;font-weight:700;letter-spacing:.05em;text-transform:uppercase;padding:3px 8px;border-radius:4px;line-height:1;white-space:nowrap}
				.cgpt-ssr-brand{color:#E7534F}
				.cgpt-ssr-tagline{font-size:16px;color:#222;margin:0 0 32px;line-height:28px}
				.cgpt-ssr-card{background:#fff;border:1px solid #e2e8f0;border-radius:4px;box-shadow:0 20px 25px -5px rgba(0,0,0,.1),0 8px 10px -6px rgba(0,0,0,.1);padding:24px;text-align:left}
				.cgpt-ssr-input{display:flex;align-items:center;justify-content:space-between;gap:8px;border:1px solid #e2e8f0;border-radius:4px;padding:12px;margin-bottom:24px;box-shadow:0 1px 2px rgba(0,0,0,.05)}
				.cgpt-ssr-input-placeholder{color:#838383;font-size:14px;font-weight:700;overflow:hidden;text-overflow:ellipsis;white-space:nowrap}
				.cgpt-ssr-send-btn{flex-shrink:0;width:36px;height:36px;border-radius:4px;background:#F4574F;opacity:.5;color:#fff;display:flex;align-items:center;justify-content:center;font-size:16px;line-height:1}
				.cgpt-ssr-chips{display:grid;grid-template-columns:repeat(3,1fr);gap:8px}
				.cgpt-ssr-chip{min-height:50px;border-radius:4px;background:#FDF1F1;cursor:pointer;transition:background-color .15s ease}
				.cgpt-ssr-chip:hover{background:#fbe3e3}
				@media (min-width:640px){
					.cgpt-ssr-card{padding:32px}
					.cgpt-ssr-chips{gap:12px}
				}
				@media (max-width:639.98px){
					.cgpt-ssr-hero{padding:24px 0 32px}
					.cgpt-ssr-title{font-size:28px;line-height:33.6px;letter-spacing:-0.7px}
					.cgpt-ssr-badge{font-size:9px;padding:2px 6px}
					.cgpt-ssr-tagline{font-size:13px;margin-bottom:16px;line-height:18.85px}
					.cgpt-ssr-card{padding:16px}
					.cgpt-ssr-input{padding:6px}
					.cgpt-ssr-send-btn{width:32px;height:32px}
					.cgpt-ssr-chips{grid-template-columns:1fr}
				}
				.cgpt-ssr-chip-text{display:flex;align-items:center;justify-content:flex-start;text-align:left;padding:12px 16px;font-size:13px;line-height:24px;color:#000;background:#FDF1F1}
				/* First-interaction loading affordance: the placeholder's
				   chips/input have no handler of their own until the real
				   widget bundle mounts and replaces this markup outright
				   (see enqueue_active_class_behavior()'s click listener,
				   which adds this class on click). Without this, a click
				   that lands before the bundle finishes loading looks like
				   nothing happened at all for however long that takes. */
				.cgpt-ssr-card{position:relative}
				.cgpt-ssr-hero.cgpt-ssr-loading .cgpt-ssr-input,
				.cgpt-ssr-hero.cgpt-ssr-loading .cgpt-ssr-chips{opacity:.45;pointer-events:none}
				.cgpt-ssr-hero.cgpt-ssr-loading .cgpt-ssr-card::after{
					content:"";
					position:absolute;
					top:50%;
					left:50%;
					width:28px;
					height:28px;
					margin:-14px 0 0 -14px;
					border:3px solid #e5e7eb;
					border-top-color:#E7534F;
					border-radius:50%;
					animation:cgpt-ssr-spin .7s linear infinite;
				}
				@keyframes cgpt-ssr-spin{to{transform:rotate(360deg)}}
				@media (prefers-reduced-motion: reduce){
					.cgpt-ssr-hero.cgpt-ssr-loading .cgpt-ssr-card::after{animation:none}
				}
			</style>
			<?php
		}

		$example_questions = ! empty( $settings['example_questions'] ) ? $settings['example_questions'] : array();
		$tagline           = ! empty( $settings['try_asking_questions_msg'] ) ? $settings['try_asking_questions_msg'] : 'Find the insight. Frame your message. All in one place.';
		$input_placeholder = ! empty( $settings['default_prompt'] ) ? $settings['default_prompt'] : 'Ask me about a topic, persona, or sector.';

		// Consumed by the widget bundle's own WelcomeMessage fetch effect
		// (patched to check this before hitting the network) - keyed by
		// agent id so multiple [customgpt_chat] instances on one page
		// with different agent_id overrides don't collide.
		?>
		<script nowprocket data-no-minify="1">
		window.__cgpt_prefetched_settings = window.__cgpt_prefetched_settings || {};
		window.__cgpt_prefetched_settings[<?php echo wp_json_encode( (string) $atts['agent_id'] ); ?>] = <?php echo wp_json_encode( $settings ? $settings : array(), JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP ); ?>;
		</script>
		<div class="cgpt-ssr-hero">
			<div class="cgpt-ssr-hero-inner">
				<h1 class="cgpt-ssr-title"><span class="cgpt-ssr-brand"><?php echo esc_html( $this->get_heading_brand() ); ?></span> <?php echo esc_html( $this->get_heading_suffix() ); ?><?php echo $this->show_beta_badge() ? '<span class="cgpt-ssr-badge">BETA</span>' : ''; ?></h1>
				<p class="cgpt-ssr-tagline"><?php echo esc_html( $tagline ); ?></p>
				<div class="cgpt-ssr-card">
					<div class="cgpt-ssr-input">
						<span class="cgpt-ssr-input-placeholder"><?php echo esc_html( $input_placeholder ); ?></span>
						<span class="cgpt-ssr-send-btn" aria-hidden="true"><svg width="14" height="14" viewBox="0 0 16 14" fill="none" xmlns="http://www.w3.org/2000/svg"><path d="M8.92807 1.7007L12.8779 6.00392L0.914461 6.00392C0.410041 6.00392 -3.01113e-07 6.45099 -2.79207e-07 7.00017C-2.57298e-07 7.54944 0.410041 7.99651 0.914461 7.99651L12.8779 7.99651L8.92807 12.2994C8.5824 12.676 8.58264 13.3325 8.92807 13.7084C9.10053 13.8964 9.3305 14 9.57469 14C9.81886 14 10.0486 13.8964 10.2213 13.7084L15.7327 7.7041C15.7538 7.68129 15.7739 7.65693 15.7929 7.63164L15.8217 7.58986C15.8301 7.57789 15.8385 7.56584 15.8461 7.55328C15.8545 7.53944 15.8621 7.52509 15.8726 7.50586L15.9311 7.38042L15.9954 7.09886C15.9985 7.06605 16 7.03315 16 7.00043C16 6.96727 15.9982 6.93395 15.9954 6.90105L15.9824 6.80706C15.9802 6.79347 15.9769 6.78014 15.9692 6.74724L15.9407 6.64855L15.8464 6.44757C15.839 6.43518 15.8304 6.42296 15.8123 6.39656L15.7927 6.3681C15.7739 6.34315 15.754 6.31897 15.7324 6.29573L10.2213 0.29181C10.0486 0.103651 9.81886 1.43701e-06 9.57469 1.44871e-06C9.3305 1.4604e-06 9.10053 0.103651 8.92807 0.29181C8.5824 0.668385 8.58264 1.32464 8.92807 1.7007Z" fill="currentColor"></path></svg></span>
					</div>
					<div class="cgpt-ssr-chips">
						<?php if ( ! empty( $example_questions ) ) : ?>
							<?php foreach ( $example_questions as $question ) : ?>
								<div class="cgpt-ssr-chip cgpt-ssr-chip-text"><?php echo esc_html( (string) $question ); ?></div>
							<?php endforeach; ?>
						<?php else : ?>
							<div class="cgpt-ssr-chip"></div>
							<div class="cgpt-ssr-chip"></div>
							<div class="cgpt-ssr-chip"></div>
						<?php endif; ?>
					</div>
				</div>
			</div>
		</div>
		<?php
		return ob_get_clean();
	}

	/**
	 * Usage:
	 *   [customgpt_chat]
	 *   [customgpt_chat mode="floating" position="bottom-right" theme="dark"]
	 *   [customgpt_chat mode="embedded" width="100%" height="600px"]
	 *   [customgpt_chat agent_id="123"]   (override agent per-instance; the API key always stays server-side)
	 */
	public function render_shortcode( $atts ) {
		if ( ! $this->current_user_can_see_widget() ) {
			return '';
		}

		$atts = shortcode_atts(
			array(
				'agent_id'   => $this->get_agent_id(),
				'agent_name' => '',
				'mode'       => 'embedded', // embedded | floating
				'position'   => 'bottom-right',
				'theme'      => 'light',
				// Wider/shorter than a typical chat-bubble box: the hero
				// layout (title + tagline + input + 3-column question
				// pills) needs room to breathe horizontally, and doesn't
				// need much height until a real conversation starts.
				// Height defaults to "auto" so the box only takes up as
				// much vertical space as its content needs at rest; it
				// expands to a fixed size on its own once activated (see
				// enqueue_active_class_behavior()).
				//
				// A flat "900px" here was wider than most phone screens,
				// so on mobile the browser had to shrink the whole widget
				// (and everything in it - text included) just to make it
				// fit, instead of the hero content reflowing to the
				// screen the way the rest of the page does. min() caps it
				// at 900px on desktop (unchanged from before) but falls
				// back to the actual viewport width minus 40px - i.e. a
				// flush 20px on each side - on any screen narrower than
				// that, matching the ~20px side margin the rest of the
				// page already uses below this widget.
				'width'      => 'min(900px, calc(100vw - 40px))',
				'height'     => 'auto',
			),
			$atts,
			'customgpt_chat'
		);

		if ( ! file_exists( $this->widget_js_path() ) ) {
			if ( current_user_can( 'manage_options' ) ) {
				return '<p style="border:1px solid #d63638;padding:10px;color:#d63638;">CustomGPT widget: dist/widget/customgpt-widget.b16.min.js is missing from the plugin folder. (Only visible to admins.)</p>';
			}
			return '';
		}

		self::$instance_count++;
		$container_id = 'customgpt-chat-' . self::$instance_count;

		$this->enqueue_widget_script();

		// The widget builds request URLs as apiBaseUrl + '/projects/...'.
		// Ending the base in "&path=" means that concatenation lands the
		// widget's own sub-path straight into our "path" query var.
		$proxy_base = add_query_arg(
			array( 'action' => 'customgpt_proxy' ),
			admin_url( 'admin-ajax.php' )
		) . '&path=';

		$config = array(
			'agentId'    => $atts['agent_id'],
			// The chat/conversation code path reads apiBaseUrl (string-
			// concatenates it with endpoints directly). The agent-details
			// code path (name, avatar, example questions) reads a
			// DIFFERENT key, apiUrl, and silently falls back to its own
			// hardcoded "/api/proxy" (relative to this page's own origin,
			// which doesn't exist here) if apiUrl isn't set — even though
			// apiBaseUrl is set correctly. Both must point at the proxy.
			'apiBaseUrl' => $proxy_base,
			'apiUrl'     => $proxy_base,
			'mode'       => $atts['mode'],
			'theme'      => $atts['theme'],
			// The widget's own JS has internal width/height defaults
			// (400px/600px) that it applies directly to the container at
			// mount time, overriding whatever inline CSS we put on the
			// wrapper div below. These must be passed into init() itself,
			// not just set as HTML/CSS, or they're silently ignored.
			'width'      => $atts['width'],
			'height'     => $atts['height'],
		);

		if ( ! empty( $atts['agent_name'] ) ) {
			$config['agentName'] = $atts['agent_name'];
		}

		ob_start();

		if ( 'embedded' === $atts['mode'] ) {
			$config['containerId'] = $container_id;
			$prefetched_settings    = $this->fetch_agent_settings_cached( $atts['agent_id'] );
			printf(
				// margin:0 auto matches what the widget's own JS applies to
				// this same element once it mounts (see render() in
				// widget/index.tsx: Object.assign(this.container.style,
				// {..., margin:"0 auto"})). Without it here too, the SSR
				// placeholder sits flush left against its parent for
				// however long the JS bundle takes to load, then visibly
				// snaps into centered position the instant it mounts -
				// exactly the jump reported.
				'<div id="%1$s" class="customgpt-chat-embed" style="width:%2$s;height:%3$s;margin:0 auto;display:block;">%4$s</div>' . "\n",
				esc_attr( $container_id ),
				esc_attr( $atts['width'] ),
				esc_attr( $atts['height'] ),
				// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- render_hero_placeholder_html() escapes every dynamic value it prints (esc_html for text, wp_json_encode for the script payload); nothing here is printed raw.
				$this->render_hero_placeholder_html( $atts, $prefetched_settings )
			);
			$this->enqueue_active_class_behavior();
			$this->enqueue_heading_patch_behavior();
		} else {
			$config['position']        = $atts['position'];
			self::$lazy_load_eligible = false;
		}
		$this->enqueue_terms_link_patch_behavior();
		$this->enqueue_feedback_patch_behavior();
		$this->enqueue_feedback_visibility_style();
		$this->enqueue_table_responsive_style();
		$this->enqueue_beta_badge_override_style();
		$this->enqueue_gated_preview_override_script();
		?>
		<script nowprocket data-no-minify="1">
		( function () {
			function initCustomGPT() {
				CustomGPTWidget.init( <?php echo wp_json_encode( $config, JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP ); ?> );
			}
			// Doesn't call CustomGPTWidget.init() itself, and doesn't poll
			// for CustomGPTWidget to become defined either - the JS bundle
			// that defines it is no longer loaded unconditionally at page
			// load (see enqueue_widget_script()/enqueue_active_class_behavior()
			// for why: every page load was eagerly creating a real,
			// permanently orphaned CustomGPT conversation even for visitors
			// who never opened the chat, confirmed live - nearly 2000
			// leaked conversations/localStorage entries from testing alone).
			// This just registers itself to run once the bundle actually
			// finishes loading, whenever that ends up being triggered.
			window.__cgptPendingInits = window.__cgptPendingInits || [];
			window.__cgptPendingInits.push( initCustomGPT );
		} )();
		</script>
		<?php

		return ob_get_clean();
	}

	/**
	 * Finds every *.chunk.js file that belongs to the CURRENT build,
	 * next to customgpt-widget.js. Webpack gives these content-hashed
	 * names that change on every build (e.g.
	 * 19.83a53b190e9820ed998d.chunk.js), so we can't hardcode filenames.
	 *
	 * Reads dist/widget/chunks-manifest.json (written by
	 * scripts/copy-widget-assets.js during `npm run build:widget`) for
	 * the authoritative list, falling back to a bare glob only if that
	 * manifest is missing (e.g. a zip built before this fix existed).
	 *
	 * The manifest matters because if a new zip is ever extracted on top
	 * of an older deployment without first emptying dist/widget/ (easy
	 * to do by accident - the folder still "exists" either way), a bare
	 * glob picks up BOTH the old build's leftover chunk files and the
	 * new ones. Those get pushed into the same global webpack chunk
	 * registry; since chunk IDs are small sequential integers assigned
	 * per build, an old chunk and a new chunk can collide on the same ID
	 * while containing completely different modules - producing the
	 * exact "Cannot read properties of undefined (reading 'default')"
	 * class of failure (or a silently blank widget) this plugin has hit
	 * before, just triggered by stale leftovers instead of missing
	 * files. The manifest sidesteps this entirely: only the files this
	 * specific build actually produced get enqueued, regardless of what
	 * else is sitting in the folder.
	 */
	private function chunk_js_paths() {
		$dir = plugin_dir_path( __FILE__ ) . 'dist/widget/';
		$manifest_path = $dir . 'chunks-manifest.json';

		if ( file_exists( $manifest_path ) ) {
			$manifest_json = file_get_contents( $manifest_path );
			$manifest      = json_decode( (string) $manifest_json, true );

			if ( is_array( $manifest ) && ! empty( $manifest['chunks'] ) && is_array( $manifest['chunks'] ) ) {
				$paths = array();
				foreach ( $manifest['chunks'] as $chunk_filename ) {
					// Guard against path traversal / anything unexpected in
					// a manifest that's still just a JSON file on disk.
					$chunk_filename = basename( (string) $chunk_filename );
					$chunk_path     = $dir . $chunk_filename;
					if ( file_exists( $chunk_path ) ) {
						$paths[] = $chunk_path;
					}
				}
				return $paths;
			}
		}

		// Fallback for zips built before the manifest existed.
		$found = glob( $dir . '*.chunk.js' );
		return $found ? $found : array();
	}

	private function enqueue_widget_script() {
		if ( self::$script_enqueued ) {
			return;
		}
		self::$script_enqueued = true;

		$widget_src  = $this->widget_js_url();
		$vendors_src = $this->vendors_js_url();
		$css_src     = $this->widget_css_url();
		$has_vendors = file_exists( $this->vendors_js_path() );
		$has_css     = file_exists( $this->widget_css_path() );

		$chunk_srcs = array();
		foreach ( $this->chunk_js_paths() as $chunk_path ) {
			$chunk_srcs[] = plugins_url( 'dist/widget/' . basename( $chunk_path ), __FILE__ );
		}

		add_action(
			'wp_footer',
			function () use ( $widget_src, $vendors_src, $css_src, $has_vendors, $has_css, $chunk_srcs ) {
				$bundle_urls = array(
					'css'     => $has_css ? $css_src : null,
					'vendors' => $has_vendors ? $vendors_src : null,
					'chunks'  => $chunk_srcs,
					'widget'  => $widget_src,
				);
				?>
				<script nowprocket data-no-minify="1">
				( function () {
					// Loads the widget bundle (CSS + vendors.js + every
					// *.chunk.js + customgpt-widget.js) ON DEMAND instead of
					// as blocking <script src> tags printed unconditionally
					// into every page load. That old approach had two real
					// costs, both confirmed live on this site: ~13
					// synchronous, undequeueable script tags (this plugin
					// prints them directly rather than through
					// wp_enqueue_script(), so no theme/optimization plugin
					// can defer them) adding real weight before
					// DOMContentLoaded on every single pageview, AND -
					// worse - CustomGPTWidget.init() firing immediately for
					// everyone meant a real POST /conversations on the
					// CustomGPT backend for every visitor, whether or not
					// they ever opened the chat. Confirmed via localStorage
					// inspection: nearly 2000 permanently orphaned
					// conversations accumulated from testing alone. The
					// bundle's own compiled code has no config flag to
					// disable this (checked directly), so this has to be
					// solved by controlling WHEN the bundle loads at all
					// instead.
					//
					// vendors.js and every *.chunk.js file must still load
					// and execute BEFORE customgpt-widget.js - same
					// dependency as before, just resolved with chained
					// promises instead of synchronous script order.
					// Skipping any of them throws "Cannot read properties
					// of undefined (reading 'default')" partway through
					// init.
					//
					// The vendors.js/widget.js/CSS bytes are already
					// preloaded via <link rel="preload"> in <head> (see
					// maybe_print_resource_hints()) purely for LCP, so by
					// the time anything actually calls this function
					// they're normally already sitting in the browser's
					// cache - this just controls when they're allowed to
					// EXECUTE, not when they're allowed to download.
					var bundleUrls = <?php echo wp_json_encode( $bundle_urls, JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP ); ?>;
					var loading = false;
					var ready   = false;

					function loadScript( src ) {
						return new Promise( function ( resolve, reject ) {
							var s = document.createElement( 'script' );
							s.src = src;
							s.setAttribute( 'nowprocket', '' );
							s.setAttribute( 'data-no-minify', '1' );
							s.onload  = resolve;
							s.onerror = reject;
							document.body.appendChild( s );
						} );
					}

					// Reproduced live: requestIdleCallback's "timeout"
					// option is only a best-effort guarantee, not a real
					// one. Clicking a chip immediately after the SSR hero
					// paints - before this heavy page's other scripts
					// (GTM, HubSpot, MemberPress, a separate
					// cdn.customgpt.ai chat-toggle embed, etc.) finish
					// their own startup work - captured a case where the
					// idle callback never fired at all, not even after
					// its 1500ms timeout: the tab stayed genuinely
					// unresponsive for 30+ seconds, __cgptStartWidgetLoad
					// never got past this gate, none of the real bundle's
					// <script> tags were ever added to the page, and
					// window.CustomGPTWidget stayed undefined - the exact
					// permanent-looking hang being reported. A plain
					// setTimeout still gets the actual bundle-loading work
					// off of the click handler's own call stack (the
					// original goal here), but Chrome schedules it far
					// more reliably than an idle callback under
					// contention - it doesn't wait for true idle time, so
					// it can't be starved the same way.
					function runWhenIdle( fn ) {
						setTimeout( fn, 50 );
					}

					window.__cgptStartWidgetLoad = function () {
						if ( ready || loading ) {
							return;
						}
						loading = true;

						// The actual work is deferred to an idle moment
						// rather than running synchronously inside the
						// click handler. Confirmed live: this page loads a
						// LOT of third-party JS (GTM, HubSpot, MemberPress,
						// analytics, etc.) that's often still initializing
						// for a second or two after the page first looks
						// interactive - clicking a hero chip that early,
						// before this change, queued ~14 file loads plus
						// React mounting right into that contention and
						// made the tab unresponsive for a stretch.
						// Previously the bundle loaded via blocking
						// <script src> tags BEFORE the page ever became
						// interactive, so this contention never had a
						// chance to happen; now that the page is
						// interactive immediately, this is the fix that
						// keeps a very-early click from competing with the
						// rest of the page's own startup work.
						runWhenIdle( function () {
							// CSS and the JS bundle download in parallel
							// for speed, but BOTH must finish before
							// anything is allowed to call
							// CustomGPTWidget.init() - the real widget's
							// whole layout is built entirely on Tailwind
							// utility classes, so mounting even one tick
							// before the stylesheet finishes loading
							// renders it completely unstyled (effectively
							// invisible - missing heading, chips,
							// everything) until the CSS catches up a moment
							// later. Confirmed live: without this, the
							// popup opens showing a blank box for a
							// noticeable stretch before the real hero
							// content suddenly appears.
							var cssPromise = Promise.resolve();
							if ( bundleUrls.css ) {
								cssPromise = new Promise( function ( resolve ) {
									var link = document.createElement( 'link' );
									link.rel  = 'stylesheet';
									link.href = bundleUrls.css;
									// Resolve on error too rather than
									// blocking forever if the stylesheet
									// fails to load - an unstyled widget is
									// still better than one that never
									// mounts at all.
									link.onload  = resolve;
									link.onerror = resolve;
									document.head.appendChild( link );
								} );
							}

							var scriptsPromise = ( bundleUrls.vendors ? loadScript( bundleUrls.vendors ) : Promise.resolve() )
								.then( function () {
									return Promise.all( ( bundleUrls.chunks || [] ).map( loadScript ) );
								} )
								.then( function () {
									return loadScript( bundleUrls.widget );
								} );

							Promise.all( [ cssPromise, scriptsPromise ] )
								.then( function () {
									ready = true;
									var pending = window.__cgptPendingInits || [];
									window.__cgptPendingInits = [];
									pending.forEach( function ( fn ) {
										fn();
									} );
								} )
								.catch( function () {
									// Let a later trigger (another click)
									// retry rather than getting
									// permanently stuck.
									loading = false;
								} );
						} );
					};

					// Triggers the same widget load as a genuine
					// chip/input click, but on the first sign of real
					// visitor engagement (mouse movement, scroll, a key
					// press, or a touch) instead of waiting for a
					// deliberate click on a hero question. This keeps the
					// original reason lazy-loading exists at all intact -
					// a visitor who never engages with the page at all
					// (an instant bounce, most bots) never triggers
					// CustomGPTWidget.init() and never creates a
					// CustomGPT conversation on the backend for nothing -
					// while giving the widget the ENTIRE "landed on page
					// -> started reading/scrolling" window to finish
					// mounting, rather than only the tail end of a single
					// click. That's what actually closes the race:
					// pendingSsrIntent/replaySsrIntent/clickChipWithRetry
					// above exist purely to bridge the gap between a
					// click on the static SSR placeholder and the real,
					// async-mounted widget - the narrower that gap, the
					// less that bridging logic (which has already been
					// shown to fail under real network conditions in
					// several different ways: a duplicated conversation,
					// a swallowed click with no response ever arriving,
					// a hero left stuck open) is ever actually relied on.
					// It's left in place as a fallback for the rare
					// visitor who somehow clicks before any of these
					// events fire, not removed.
					//
					// { once: true } means each listener removes itself
					// after firing once; __cgptStartWidgetLoad() is
					// already idempotent (early-returns once loading or
					// ready), so it's harmless for more than one of these
					// events to fire before the bundle finishes loading.
					var engagementEvents = [ 'mousemove', 'scroll', 'keydown', 'touchstart', 'pointerdown' ];
					engagementEvents.forEach( function ( evt ) {
						document.addEventListener( evt, window.__cgptStartWidgetLoad, { passive: true, once: true } );
					} );
				} )();
				</script>
				<?php
			},
			// Priority no longer matters relative to
			// enqueue_active_class_behavior()'s wp_footer hook the way it
			// used to - this hook no longer prints any blocking
			// <script src> tags for enqueue_active_class_behavior()'s
			// click listeners to race against. Left at 20 anyway since
			// there's no reason to change it.
			20
		);
	}

	/**
	 * Wires up the "expand to fullscreen on interaction" behaviour so
	 * this self-hosted widget matches the chat box already used
	 * elsewhere on this site (researchstaging1.adapt.com.au homepage):
	 * clicking or focusing anything inside the widget adds a
	 * `cgpt-active` class to <body>; a matching CSS block below expands
	 * the widget into a centered fixed-position overlay with a dimmed
	 * backdrop and the same "rise" animation used there. Escape, or a
	 * click outside the widget, collapses it back down.
	 *
	 * Because this widget renders straight into the page DOM (no
	 * cross-origin iframe), a plain document-level click/focus listener
	 * is enough — no postMessage bridge needed, unlike the iframe-based
	 * embed on the homepage.
	 *
	 * Runs once per page regardless of how many [customgpt_chat]
	 * instances it contains.
	 */
	private function enqueue_active_class_behavior() {
		if ( self::$active_class_wired ) {
			return;
		}
		self::$active_class_wired = true;

		add_action(
			'wp_footer',
			function () {
				?>
				<style>
					body.cgpt-active { overflow: hidden; }
					body.cgpt-active::before {
						content: "";
						position: fixed;
						inset: 0;
						background: rgba( 0, 0, 0, .5 );
						z-index: 999998;
						animation: cgpt-fade .4s ease both;
					}
					.customgpt-chat-embed {
						transition: none;
					}
					body.cgpt-active .customgpt-chat-embed {
						position: fixed !important;
						inset: 0;
						margin: auto !important;
						z-index: 999999;
						width: min( 95%, 1200px ) !important;
						height: min( 800px, 90vh ) !important;
						max-height: 90vh !important;
						animation: cgpt-rise .5s cubic-bezier( .22, 1, .36, 1 ) both;
					}
					/* The React widget's own root element has its own
					   fixed 600px/400px sizing baked in; force it to fill
					   whatever size the fullscreen overlay above is, so
					   the chat itself actually expands too. */
					body.cgpt-active .customgpt-chat-embed > * {
						width: 100% !important;
						height: 100% !important;
					}
					/* The host site's own theme applies a global
					   text-transform: uppercase to form fields, which was
					   bleeding into the hero input's placeholder ("ASK ME
					   ABOUT A TOPIC, PERSONA, OR SECTOR."). Reset it back to
					   normal case here and apply the requested placeholder
					   styling, scoped to just this widget. */
					.customgpt-chat-embed textarea {
						text-transform: none !important;
					}
					.customgpt-chat-embed textarea::placeholder {
						text-transform: none !important;
						font-size: 14px !important;
						font-weight: 700 !important;
						color: #838383 !important;
					}
					/* Tailwind Typography writes its .prose hr rule with
					   :where(), which has zero specificity on purpose (so
					   consumers can override it) - meaning almost any
					   normal-specificity hr rule from the host theme beats
					   it, collapsing the divider to invisible. Restore it
					   here, scoped to just this widget. */
					.customgpt-chat-embed .prose hr {
						height: 1px !important;
						width: 100% !important;
					}
					/* Loading overlay shown between clicking an example
					   question/input on the REAL (already-mounted) widget's
					   hero screen and the chat view actually mounting - see
					   showHeroTransitionOverlay() below. Appended as a
					   sibling of .customgpt-chat-embed, not inside it, so it
					   can never be wiped by a React re-render. z-index sits
					   above both the fullscreen widget (999999) and its
					   backdrop (999998). */
					#cgpt-transition-overlay {
						position: fixed;
						inset: 0;
						margin: auto;
						z-index: 1000000;
						width: min( 95%, 1200px );
						height: min( 800px, 90vh );
						max-height: 90vh;
						border-radius: 4px;
						background: #fff;
						display: flex;
						align-items: center;
						justify-content: center;
						animation: cgpt-fade .2s ease both;
					}
					.cgpt-transition-spinner {
						width: 36px;
						height: 36px;
						border: 4px solid #e5e7eb;
						border-top-color: #E7534F;
						border-radius: 50%;
						animation: cgpt-transition-spin .7s linear infinite;
					}
					/* Actually hides the real widget's own content while
					   the overlay above is up, rather than only relying on
					   the overlay's opacity/z-index to visually mask it -
					   an opaque overlay can still show faint bleed-through
					   depending on stacking context, this can't. Purely a
					   stylesheet rule (no DOM/attribute changes), so it's
					   safe from React re-renders and reverts instantly
					   just by removing the body class. */
					body.cgpt-content-hidden .customgpt-chat-embed > * {
						visibility: hidden !important;
					}
					@keyframes cgpt-transition-spin {
						to { transform: rotate( 360deg ); }
					}
					@media ( prefers-reduced-motion: reduce ) {
						.cgpt-transition-spinner {
							animation: none !important;
						}
					}
					@keyframes cgpt-rise {
						0%   { opacity: 0; transform: translateY( 28px ) scale( .96 ); }
						100% { opacity: 1; transform: none; }
					}
					@keyframes cgpt-fade {
						0%   { opacity: 0; }
						100% { opacity: 1; }
					}
					@media ( prefers-reduced-motion: reduce ) {
						body.cgpt-active .customgpt-chat-embed,
						body.cgpt-active::before {
							animation: none !important;
						}
					}
				</style>
				<script nowprocket data-no-minify="1">
				( function () {
					// Opening the popup is handled entirely by the React
					// app itself (ChatContainer's handleExamplePrompt and
					// handleSendMessage both call
					// document.body.classList.add('cgpt-active') directly),
					// scoped to exactly two triggers: clicking an example
					// question chip, or submitting the hero input with
					// typed text. This script does NOT add any other
					// "click/focus anywhere in the widget opens it"
					// listener on top of that - only closing (reset) is
					// handled here, plus a watchdog that guards against the
					// popup ever closing itself outside of an explicit
					// close action.
					function resetAndDeactivate() {
						var btn = document.querySelector( '.customgpt-chat-embed [aria-label="New conversation"]' );
						if ( btn ) {
							btn.click();
						} else {
							document.body.classList.remove( 'cgpt-active' );
						}
					}

					// The widget's own "New conversation" (pencil) and
					// "Close" (X) buttons already add/remove cgpt-active
					// (and reset the conversation) themselves.
					function isOwnChromeButton( target ) {
						return !!( target.closest && (
							target.closest( '.customgpt-chat-embed [aria-label="New conversation"]' ) ||
							target.closest( '.customgpt-chat-embed [aria-label="Close"]' )
						) );
					}

					// Any removal of cgpt-active must be preceded by one of
					// these three intentional close actions (pencil/X click,
					// click outside the widget, or Escape). The watchdog
					// below uses this flag to tell "the user meant to close
					// this" apart from "something else made it disappear" -
					// e.g. a timing edge case during the send flow that
					// otherwise made the popup look like it silently closed
					// itself right after asking a question.
					var resetRequested = false;
					function markResetRequested() {
						resetRequested = true;
						setTimeout( function () { resetRequested = false; }, 1000 );
					}

					// Response-in-flight tracking, used below to block
					// closing the widget (via the X button, clicking
					// outside it, or Escape) while an answer is still being
					// generated or typed out - otherwise the widget's own
					// close/reset handler discards it outright. Two
					// separate signals feed this, covering two separate
					// windows: the compiled bundle disables its own
					// textarea for its entire request lifecycle (thinking
					// + streaming, driven by a single internal boolean -
					// see dist/widget/), which covers everything from the
					// moment a conversation already exists onward; but the
					// EARLIER window - conversation creation, before the
					// chat view has even mounted - has no such signal from
					// the bundle, since the textarea doesn't reflect that
					// state at all. showHeroTransitionOverlay()'s own
					// overlay element is up for exactly that earlier
					// window, so its presence is used as the second
					// signal.
					var responseInFlight = false;
					function updateResponseInFlight() {
						var textarea = document.querySelector( '.customgpt-chat-embed textarea' );
						var transitioning = !! document.getElementById( 'cgpt-transition-overlay' );
						responseInFlight = transitioning || !! ( textarea && textarea.disabled );
					}
					updateResponseInFlight();
					new MutationObserver( updateResponseInFlight ).observe( document.body, {
						attributes: true,
						attributeFilter: [ 'disabled' ],
						childList: true,
						subtree: true,
					} );

					document.addEventListener(
						'click',
						function ( e ) {
							if ( isOwnChromeButton( e.target ) ) {
								if ( responseInFlight && e.target.closest( '.customgpt-chat-embed [aria-label="Close"]' ) ) {
									// Block the click from ever reaching the
									// widget's own close handler.
									e.preventDefault();
									e.stopPropagation();
									return;
								}
								markResetRequested();
								return;
							}
							if ( ! ( e.target.closest && e.target.closest( '.customgpt-chat-embed' ) ) ) {
								if ( document.body.classList.contains( 'cgpt-active' ) ) {
									if ( responseInFlight ) {
										return;
									}
									markResetRequested();
									resetAndDeactivate();
								}
							}
						},
						true
					);

					document.addEventListener( 'keydown', function ( e ) {
						if ( 'Escape' === e.key ) {
							if ( responseInFlight ) {
								return;
							}
							markResetRequested();
							resetAndDeactivate();
						}
					} );

					// Loading overlay for the REAL (already-mounted)
					// widget's hero screen. cgpt-active flips to true
					// within milliseconds of clicking an example question
					// or submitting the input (confirmed live via network
					// tracing), and the popup expands to fullscreen just as
					// fast - but the hero screen underneath (heading,
					// tagline, chips) doesn't change until the chat view
					// actually mounts, which depends on real network calls
					// (creating a conversation, fetching settings) that can
					// take several seconds, especially for the first
					// message of a session. Without this, that wait reads
					// as the whole widget freezing. cgpt-hero-wrap and
					// cgpt-msg-row are the compiled bundle's own dedicated
					// hook classes (confirmed in dist/widget/ - not
					// Tailwind utilities, so they're stable to select on)
					// for the hero screen and an individual chat message
					// row respectively; there's no dedicated class for the
					// chat container itself, so "hero gone or a message
					// row exists" is the most reliable signal available
					// that the transition finished.
					function showHeroTransitionOverlay() {
						if ( document.getElementById( 'cgpt-transition-overlay' ) ) {
							return;
						}
						var overlay = document.createElement( 'div' );
						overlay.id = 'cgpt-transition-overlay';
						overlay.innerHTML = '<div class="cgpt-transition-spinner"></div>';
						document.body.appendChild( overlay );
						document.body.classList.add( 'cgpt-content-hidden' );

						var removed = false;
						function remove() {
							if ( removed ) {
								return;
							}
							removed = true;
							observer.disconnect();
							clearTimeout( safetyTimer );
							document.body.classList.remove( 'cgpt-content-hidden' );
							if ( overlay.parentNode ) {
								overlay.parentNode.removeChild( overlay );
							}
						}

						// Confirmed live via instrumented timing trace: the
						// bundle briefly UNMOUNTS AND REMOUNTS the hero
						// screen mid-transition (e.g. heroWrap gone at
						// +7524ms, back again at +7617ms, gone for good
						// only at +8381ms when the first real message row
						// finally appears) - a transient re-render inside
						// the compiled bundle itself, not something this
						// plugin controls. Keying removal off "hero is
						// gone" (as an earlier version of this did) fires
						// on that first flicker and re-exposes the
						// momentarily-remounted hero underneath. A
						// .cgpt-msg-row appearing is the one signal that
						// held stable in that trace - it only ever flips
						// true once, exactly when the transition is
						// actually, finally done. Scoped to this widget's
						// own container in case multiple [customgpt_chat]
						// instances exist on one page.
						var observer = new MutationObserver( function () {
							if ( document.querySelector( '.customgpt-chat-embed .cgpt-msg-row' ) ) {
								remove();
							}
						} );
						observer.observe( document.body, { childList: true, subtree: true } );

						// Safety net: never leave the overlay up
						// indefinitely if the expected DOM signal never
						// arrives for some unrelated reason (a bundle
						// error, a genuinely failed request, etc.) - it's
						// far better to silently reveal whatever state the
						// widget is actually in than to leave a spinner up
						// forever.
						var safetyTimer = setTimeout( remove, 20000 );
					}

					document.addEventListener(
						'click',
						function ( e ) {
							// A real submission on the hero screen happens
							// one of two ways: clicking an example-question
							// chip, or clicking the send button after
							// typing. Both should show this overlay -
							// nothing else in the hero box (the textarea,
							// its padding, the card background, any other
							// icon button that isn't a submit trigger)
							// should. The compiled bundle gives neither the
							// chips nor the send button a dedicated class
							// (confirmed by reading the minified source),
							// but the send button IS reliably
							// type="submit" (the only other type="submit"
							// button in the whole bundle lives in an
							// unrelated settings form, never inside
							// .cgpt-hero-card) - so a click counts as a
							// real submit trigger when it's ANY button
							// inside .cgpt-hero-card that's either outside
							// the input row (a chip) or is itself the
							// type="submit" send button.
							var button = e.target.closest && e.target.closest( '.cgpt-hero-card button' );
							if ( ! button ) {
								return;
							}
							var isSendButton  = 'submit' === ( button.getAttribute( 'type' ) || '' ).toLowerCase();
							var isInInputArea = !! ( button.closest( '.cgpt-input-row' ) || button.closest( '.cgpt-input-wrap' ) );
							if ( isInInputArea && ! isSendButton ) {
								return;
							}
							showHeroTransitionOverlay();
						},
						true
					);

					// Enter-to-submit on the hero's own textarea calls the
					// exact same submit handler the send button does
					// (confirmed in the compiled bundle: both the
					// textarea's onKeyDown and the form's onSubmit call
					// the same function) - but it's a keydown, not a
					// click, so the click listener above never catches it
					// on its own. Without this, submitting by pressing
					// Enter shows no loading affordance at all while the
					// conversation is created - the exact frozen-hero bug
					// this overlay exists to fix, just reached through a
					// different input method.
					document.addEventListener(
						'keydown',
						function ( e ) {
							if ( 'Enter' !== e.key || e.shiftKey ) {
								return;
							}
							var target = e.target;
							if ( ! target || 'TEXTAREA' !== target.tagName ) {
								return;
							}
							if ( ! target.closest || ! target.closest( '.cgpt-hero-card' ) ) {
								return;
							}
							if ( ! target.value || ! target.value.trim() ) {
								return;
							}
							showHeroTransitionOverlay();
						},
						true
					);

					// SSR-placeholder loading affordance (see the matching
					// CSS in render_hero_placeholder_html()). The
					// placeholder's chips/input are plain markup with no
					// handler of their own until the real widget bundle
					// finishes loading and replaces this container's
					// contents outright - this gives instant visual
					// feedback (spinner, disabled state) instead of leaving
					// a visitor looking at an unresponsive placeholder.
					// This click is now also THE trigger that starts the
					// JS bundle loading at all (see
					// enqueue_widget_script()) - the bundle no longer loads
					// unconditionally at page load, specifically so
					// visitors who never touch the widget never cause a
					// CustomGPT conversation to be created. Capture phase,
					// and never calls preventDefault/stopPropagation, so it
					// can never block whatever the widget bundle's own
					// handlers do with the same click once they're
					// attached; once React mounts it removes this markup
					// entirely, so this listener simply stops matching
					// anything on later clicks.
					var pendingSsrIntent = null;
					document.addEventListener(
						'click',
						function ( e ) {
							var target = e.target.closest && e.target.closest( '.cgpt-ssr-chip, .cgpt-ssr-input' );
							if ( ! target ) {
								return;
							}
							var hero = target.closest( '.cgpt-ssr-hero' );
							if ( hero ) {
								hero.classList.add( 'cgpt-ssr-loading' );
							}
							// Remember what the visitor was trying to do so
							// it can be replayed against the REAL hero
							// screen once the bundle finishes loading and
							// mounts (see replaySsrIntent() below) - the
							// SSR placeholder has no handler of its own to
							// act on this click itself, so without this the
							// click would otherwise just vanish and the
							// visitor would have to click again once the
							// real widget appears.
							pendingSsrIntent = target.closest( '.cgpt-ssr-chip' )
								? { type: 'chip', text: target.textContent, expires: Date.now() + 8000 }
								: { type: 'input', expires: Date.now() + 8000 };
							maybeStartWatchingForSsrIntent();
							if ( window.__cgptStartWidgetLoad ) {
								window.__cgptStartWidgetLoad();
							}
						},
						true
					);

					// Replays pendingSsrIntent (set above) against the
					// REAL, now-mounted hero screen the first time one
					// shows up in the DOM. Chip identification is by exact
					// text match (the compiled bundle gives chip buttons no
					// class of their own - see the send-button/chip
					// selectors used elsewhere in this file for the same
					// reason); a plain click on the SSR input box just
					// focuses the real textarea, since there's no typed
					// text to actually submit on its behalf.
					// Disconnected the moment its job is done (or given up on)
					// below - left running for the rest of the page's life,
					// this fires on EVERY DOM mutation anywhere on the page,
					// including the very frequent ones a streaming chat
					// response produces once a conversation is underway.
					// Confirmed live: leaving it attached indefinitely was
					// enough to make the tab hang after a successful click,
					// well after this observer's actual work was finished.
					var ssrIntentObserver = new MutationObserver( replaySsrIntent );

					function stopWatchingForSsrIntent() {
						pendingSsrIntent = null;
						ssrIntentObserver.disconnect();
					}

					// Reproduced live: replaying the visitor's click via
					// matchedButton.click() below can land before the real
					// widget's own onClick handler is actually wired up -
					// the exact same first-paint race the "Retry-once
					// workaround" further down exists to catch for genuine
					// user clicks on an already-mounted widget. That
					// workaround can't be trusted to also cover this
					// replayed click: it decides a click "worked" by
					// checking whether cgpt-active is already present, but
					// cgpt-active is very often already true by this point
					// (this same click already ran the transition-overlay
					// listener above, which adds it), so the workaround
					// sees "already active" and never retries - the
					// replayed click is silently swallowed and the widget
					// is left sitting on its own (now real, mounted) hero
					// screen indefinitely, still expanded fullscreen.
					// Confirmed live: a chip clicked within the first
					// second of page load can get stuck exactly like this
					// for 60+ seconds with zero console errors and no
					// pending network requests - nothing was ever actually
					// broken, the click just never landed.
					//
					// Verifies against a real signal instead - either a
					// message row has appeared (worked), or the hero card
					// is gone entirely for some other reason (also fine,
					// nothing left to click) - and retries the same click
					// up to twice more on a short interval otherwise.
					function clickChipWithRetry( button, text, attempt ) {
						setTimeout( function () {
							if ( document.querySelector( '.customgpt-chat-embed .cgpt-msg-row' ) ) {
								return;
							}
							var card = document.querySelector( '.customgpt-chat-embed .cgpt-hero-card' );
							if ( ! card || attempt >= 2 ) {
								return;
							}
							// attempt === 0 is the one guaranteed-necessary
							// click - the actual replay of the visitor's
							// original SSR-placeholder click, which hasn't
							// been sent yet at this point - so it must
							// always go through regardless of textarea
							// state. A first version of this fix checked
							// the textarea on every attempt including this
							// one, and that was wrong: if it happens to be
							// disabled for some unrelated reason at the
							// 500ms mark (most plausibly agent settings
							// still loading, before the real chip buttons
							// have even populated), that wrongly read as
							// "already submitted" and swallowed the
							// visitor's click entirely - no conversation,
							// no response, ever. Confirmed live: this
							// reproduced as "no response on first question
							// after page load."
							//
							// attempt >= 1 means this chain has already
							// sent one real click 500ms ago - only THEN is
							// the textarea's disabled state trustworthy as
							// "that click landed and is just slow to
							// produce content" (this site's own measured
							// first-response latency is commonly 18-30s,
							// see "frozen popup" in PROJECT-HANDOFF.md, so
							// .cgpt-msg-row alone - which only appears once
							// content actually starts streaming back - is
							// still false at the 500ms mark on nearly every
							// normal send). Checking the textarea here is
							// what stops that already-successful click from
							// being resent a second time (confirmed live:
							// paired rows with the same query/timestamp but
							// different generated answers in CustomGPT's
							// own conversation export).
							if ( attempt > 0 ) {
								var heroTextarea = card.querySelector( 'textarea' );
								if ( heroTextarea && heroTextarea.disabled ) {
									return;
								}
							}
							var buttons = card.querySelectorAll( 'button' );
							for ( var i = 0; i < buttons.length; i++ ) {
								if ( buttons[ i ].closest( '.cgpt-input-row' ) || buttons[ i ].closest( '.cgpt-input-wrap' ) ) {
									continue;
								}
								if ( buttons[ i ].textContent.trim() === text ) {
									buttons[ i ].click();
									clickChipWithRetry( buttons[ i ], text, attempt + 1 );
									return;
								}
							}
						}, 500 );
					}

					function replaySsrIntent() {
						if ( ! pendingSsrIntent ) {
							return;
						}
						if ( Date.now() > pendingSsrIntent.expires ) {
							// Gave up waiting (e.g. the chip text changed
							// between SSR render and mount, or something
							// failed).
							stopWatchingForSsrIntent();
							return;
						}
						var card = document.querySelector( '.customgpt-chat-embed .cgpt-hero-card' );
						if ( ! card ) {
							return;
						}
						if ( 'chip' === pendingSsrIntent.type ) {
							var buttons = card.querySelectorAll( 'button' );
							for ( var i = 0; i < buttons.length; i++ ) {
								if ( buttons[ i ].closest( '.cgpt-input-row' ) || buttons[ i ].closest( '.cgpt-input-wrap' ) ) {
									continue;
								}
								if ( buttons[ i ].textContent.trim() === pendingSsrIntent.text.trim() ) {
									// Only consumed on an actual match - the
									// hero card container can mount before
									// its chip buttons are populated (they
									// fill in once agent settings finish
									// loading), so clearing this earlier
									// would discard the visitor's click
									// before a match ever had a chance to
									// happen.
									var matchedButton = buttons[ i ];
									var matchedText   = pendingSsrIntent.text.trim();
									stopWatchingForSsrIntent();
									clickChipWithRetry( matchedButton, matchedText, 0 );
									return;
								}
							}
						} else {
							var textarea = card.querySelector( 'textarea' );
							if ( textarea ) {
								stopWatchingForSsrIntent();
								textarea.focus();
							}
						}
					}
					function maybeStartWatchingForSsrIntent() {
						if ( pendingSsrIntent ) {
							ssrIntentObserver.observe( document.body, { childList: true, subtree: true } );
						}
					}

					// Retry-once workaround for a first-click race inside the
					// REAL (already-mounted) widget bundle itself - distinct
					// from the SSR-placeholder case above. Confirmed live:
					// on the very first click after a page loads, the
					// example-question/input buttons can already be
					// painted and focusable (they visibly take focus)
					// before their own onClick handler is actually wired
					// up inside the compiled bundle - so the click does
					// nothing else: no conversation starts, cgpt-active
					// never gets added. Every later click on the same
					// button works fine. This is inside
					// dist/widget/customgpt-widget.b16.min.js, a pre-built
					// third-party bundle we don't edit, so we can't fix the
					// handler wiring directly - instead, if a click lands
					// inside a mounted widget and cgpt-active still hasn't
					// appeared shortly after, replay the same click once.
					// By then the real handler is virtually always
					// attached, so the replay behaves exactly like any
					// other click on an already-interactive widget.
					// Excludes the SSR placeholder (handled above) since
					// replaying a click there can never help - React
					// replaces that markup outright rather than attaching
					// handlers to it.
					var retriedClickTargets = new WeakSet();
					document.addEventListener(
						'click',
						function ( e ) {
							if ( document.body.classList.contains( 'cgpt-active' ) ) {
								return;
							}
							if ( ! ( e.target.closest && e.target.closest( '.customgpt-chat-embed' ) ) ) {
								return;
							}
							if ( e.target.closest( '.cgpt-ssr-chip, .cgpt-ssr-input' ) ) {
								return;
							}
							if ( isOwnChromeButton( e.target ) ) {
								return;
							}
							var target = e.target;
							if ( retriedClickTargets.has( target ) ) {
								return;
							}
							setTimeout( function () {
								if ( document.body.classList.contains( 'cgpt-active' ) ) {
									return;
								}
								if ( ! document.body.contains( target ) ) {
									return;
								}
								retriedClickTargets.add( target );
								target.dispatchEvent( new MouseEvent( 'click', { bubbles: true, cancelable: true, view: window } ) );
							}, 400 );
						},
						true
					);

					// Watchdog: once active, cgpt-active should only ever
					// go away because of one of the intentional close
					// actions above. If it disappears for any other reason
					// - a stray re-render, a race in the conversation-setup
					// flow, anything - put it straight back so the popup
					// can never appear to close itself mid-conversation.
					var wasActive = document.body.classList.contains( 'cgpt-active' );
					var watchdog = new MutationObserver( function () {
						var isActive = document.body.classList.contains( 'cgpt-active' );
						if ( wasActive && ! isActive && ! resetRequested ) {
							document.body.classList.add( 'cgpt-active' );
							isActive = true;
						}
						wasActive = isActive;
					} );
					watchdog.observe( document.body, { attributes: true, attributeFilter: [ 'class' ] } );
				} )();
				</script>
				<?php
			},
			// Must be lower than enqueue_widget_script()'s wp_footer
			// priority (20) - both this closure's click/focus listeners
			// and the SSR-placeholder loading-affordance listener above
			// need to be attached before the blocking
			// vendors.b16.min.js/customgpt-widget.b16.min.js <script src>
			// tags print, or a click that lands while those are still
			// downloading has nothing to catch it. This used to say
			// "priority 1" in a comment without the code actually using
			// it - both hooks were really running at 20, in registration
			// order, so this one was consistently losing the race.
			1
		);
	}

	/**
	 * Points the widget's "By using this agent, you agree to our Terms
	 * of Service." link at the URL from get_terms_url(). The compiled
	 * bundle renders that link with a hardcoded href="/terms-of-service"
	 * and never reads the dashboard setting, so this rewrites the href
	 * once the link appears, and again if the widget re-renders it.
	 * Not enqueued at all when no URL is configured anywhere.
	 */
	private function enqueue_terms_link_patch_behavior() {
		if ( self::$terms_link_patch_wired ) {
			return;
		}
		$terms_url = $this->get_terms_url();
		if ( '' === $terms_url ) {
			return;
		}
		self::$terms_link_patch_wired = true;

		add_action(
			'wp_footer',
			function () use ( $terms_url ) {
				?>
				<script nowprocket data-no-minify="1">
				( function () {
					var CGPT_TERMS_URL = <?php echo wp_json_encode( esc_url_raw( $terms_url ) ); ?>;
					var SELECTOR = 'a[href="/terms-of-service"]';

					function patchAll( root ) {
						if ( ! root || ! root.querySelectorAll ) {
							return;
						}
						if ( root.matches && root.matches( SELECTOR ) ) {
							root.setAttribute( 'href', CGPT_TERMS_URL );
						}
						var links = root.querySelectorAll( SELECTOR );
						for ( var i = 0; i < links.length; i++ ) {
							links[ i ].setAttribute( 'href', CGPT_TERMS_URL );
						}
					}

					patchAll( document );

					new MutationObserver( function ( mutations ) {
						for ( var i = 0; i < mutations.length; i++ ) {
							var m = mutations[ i ];
							if ( 'attributes' === m.type ) {
								patchAll( m.target );
								continue;
							}
							for ( var j = 0; j < m.addedNodes.length; j++ ) {
								if ( m.addedNodes[ j ].nodeType === 1 ) {
									patchAll( m.addedNodes[ j ] );
								}
							}
						}
					} ).observe( document.body, { childList: true, subtree: true, attributes: true, attributeFilter: [ 'href' ] } );
				} )();
				</script>
				<?php
			},
			20
		);
	}

	/**
	 * Works around a bug in the compiled widget bundle itself
	 * (dist/widget/customgpt-widget.b16.min.js): the "thumbs up/thumbs
	 * down" feedback UI is fully present - clicking it shows a "Thanks
	 * for your feedback!" toast - but the underlying API client this
	 * build ships with has no updateMessageFeedback() method at all, so
	 * the call throws before a single network request is ever made.
	 * Confirmed by grepping the bundle: it reads response_feedback.reaction
	 * back from the API (to show previously-saved feedback when a
	 * conversation reloads) but never sends one. CustomGPT's own
	 * officially-hosted chat.js (a separate, newer build we don't
	 * control, used by the floating widget elsewhere on this site) does
	 * have this method and does send the request - confirmed live via
	 * the browser's Network tab: PUT
	 * /projects/{id}/prompts/{promptId}/message-response-feedback with
	 * body {reaction: 2} for a "like".
	 *
	 * There's no way to patch the missing method inside the minified
	 * bundle itself from here, but the bundle conveniently exposes its
	 * internal Zustand stores on window.__customgpt_widget_stores (used
	 * for its own debug tooling), including the exact
	 * updateMessageFeedback() store action that's failing. This replaces
	 * that one action with a working implementation that performs the
	 * same optimistic local UI update the original intended, then sends
	 * the real request through this plugin's own proxy (so the API key
	 * never has to be exposed in the browser) instead of through the
	 * missing SDK method.
	 *
	 * reaction: 2 for "like" is confirmed from the live capture above;
	 * 1 for "dislike" is inferred (CustomGPT's API wasn't captured for
	 * that click) - worth confirming once this ships by trying a thumbs
	 * down and checking it shows up correctly in the CustomGPT dashboard.
	 */
	private function enqueue_feedback_patch_behavior() {
		if ( self::$feedback_patch_wired ) {
			return;
		}
		self::$feedback_patch_wired = true;

		add_action(
			'wp_footer',
			function () {
				?>
				<script nowprocket data-no-minify="1">
				( function () {
					var patchedSessions = {};

					function patchSession( sessionId ) {
						if ( patchedSessions[ sessionId ] ) {
							return;
						}
						var stores = window.__customgpt_widget_stores;
						var instances = window.__customgpt_widget_instances;
						if ( ! stores || ! stores[ sessionId ] || ! stores[ sessionId ].messageStore || ! stores[ sessionId ].conversationStore ) {
							return;
						}
						if ( ! instances || ! instances[ sessionId ] || ! instances[ sessionId ].config ) {
							return;
						}

						var apiBaseUrl = instances[ sessionId ].config.apiBaseUrl;
						var agentId    = instances[ sessionId ].config.agentId;
						if ( ! apiBaseUrl || ! agentId ) {
							return;
						}

						patchedSessions[ sessionId ] = true;

						var messageStore      = stores[ sessionId ].messageStore;
						var conversationStore = stores[ sessionId ].conversationStore;

						messageStore.setState( {
							updateMessageFeedback: function ( messageId, feedback ) {
								var state               = messageStore.getState();
								var currentConversation = conversationStore.getState().currentConversation;
								if ( ! currentConversation ) {
									return Promise.resolve();
								}

								var conversationKey = currentConversation.id.toString();
								var messages         = state.messages.get( conversationKey ) || [];
								var original          = null;
								for ( var i = 0; i < messages.length; i++ ) {
									if ( messages[ i ].id === messageId ) {
										original = messages[ i ];
										break;
									}
								}
								if ( ! original ) {
									return Promise.resolve();
								}

								// Optimistic update first, same as the widget's
								// own (broken) stock behavior intended.
								state.addMessage( conversationKey, Object.assign( {}, original, { feedback: feedback } ) );

								var reaction = 'like' === feedback ? 'liked' : 'disliked';

								// message.id (the messageId argument) is this
								// bundle's own LOCAL id - e.g. an arbitrary
								// client-generated string while a reply is still
								// streaming, "{id}-assistant" for one loaded from
								// history - never something CustomGPT's API
								// would recognize as a prompt id. The bundle's
								// own (otherwise broken) resolution logic reads
								// message.details.prompt_id for this, which looks
								// right from the bundle's own message-construction
								// code, but testing live against this build shows
								// details is left empty on a message that just
								// finished streaming in the CURRENT session - so
								// that fast path is tried first (no extra request)
								// and, when it comes up empty, this falls back to
								// asking CustomGPT directly for this conversation's
								// real message list and matching our local message
								// by its text, which is always accurate since it
								// comes straight from the API rather than this
								// bundle's own (incompletely populated) local state.
								var promptId;
								if ( original.details && original.details.prompt_id ) {
									promptId = original.details.prompt_id;
								} else {
									var idMatch = String( original.id ).match( /^(\d+)-/ );
									if ( idMatch ) {
										promptId = parseInt( idMatch[ 1 ], 10 );
									}
								}

								var sendFeedback = function ( resolvedPromptId ) {
									// Documented, API-key-authenticated endpoint
									// (from CustomGPT's own starter-kit OpenAPI spec,
									// openapi-new.json) - PUT .../conversations/{sessionId}/messages/{promptId}/feedback,
									// body {reaction: "liked"|"disliked"|"neutral"}.
									// NOT the same path the floating widget's own
									// (differently-authenticated, likely dashboard-
									// session-only) PUT .../prompts/{promptId}/message-response-feedback
									// call used - that one isn't part of the
									// documented, API-key-authenticated surface; it
									// exists under /api/v1/ too, but read-only there
									// (confirmed live: "Supported methods: GET, HEAD").
									var url = apiBaseUrl + '/projects/' + agentId + '/conversations/' + currentConversation.session_id + '/messages/' + resolvedPromptId + '/feedback';
									return fetch( url, {
										method: 'PUT',
										headers: { 'Content-Type': 'application/json' },
										body: JSON.stringify( { reaction: reaction } ),
									} ).then( function ( response ) {
										if ( ! response.ok ) {
											throw new Error( 'CustomGPT feedback request failed: ' + response.status );
										}
									} );
								};

								var lookupPromptId = function () {
									if ( promptId ) {
										return Promise.resolve( promptId );
									}
									if ( ! currentConversation.session_id ) {
										return Promise.resolve( null );
									}
									var listUrl = apiBaseUrl + '/projects/' + agentId + '/conversations/' + currentConversation.session_id + '/messages';
									return fetch( listUrl ).then( function ( response ) {
										return response.ok ? response.json() : null;
									} ).then( function ( body ) {
										if ( ! body ) {
											return null;
										}
										var list = [];
										if ( body.data && body.data.messages && Array.isArray( body.data.messages.data ) ) {
											list = body.data.messages.data;
										} else if ( Array.isArray( body.data ) ) {
											list = body.data;
										} else if ( Array.isArray( body ) ) {
											list = body;
										} else if ( body.data && Array.isArray( body.data.data ) ) {
											list = body.data.data;
										}
										var replies = list.filter( function ( item ) {
											return item && item.openai_response;
										} );
										var match = null;
										for ( var i = 0; i < replies.length; i++ ) {
											if ( replies[ i ].openai_response === original.content ) {
												match = replies[ i ];
												break;
											}
										}
										if ( ! match && replies.length > 0 ) {
											// No exact text match (formatting drift,
											// truncation, etc.) - the message this
											// button is attached to is, in every
											// layout this bundle uses feedback for,
											// the most recent reply in the
											// conversation, so that's still correct.
											match = replies[ replies.length - 1 ];
										}
										return match ? match.id : null;
									} ).catch( function () {
										return null;
									} );
								};

								return lookupPromptId().then( function ( resolvedPromptId ) {
									if ( ! resolvedPromptId ) {
										throw new Error( 'Could not determine CustomGPT prompt id for feedback' );
									}
									return sendFeedback( resolvedPromptId );
								} ).catch( function () {
									// Revert the optimistic update on failure.
									state.addMessage( conversationKey, original );
								} );
							},
						} );
					}

					function scan() {
						var instances = window.__customgpt_widget_instances;
						if ( ! instances ) {
							return;
						}
						for ( var sessionId in instances ) {
							if ( Object.prototype.hasOwnProperty.call( instances, sessionId ) ) {
								patchSession( sessionId );
							}
						}
					}

					// Poll instead of a one-shot check: window.__customgpt_widget_instances
					// only exists once CustomGPTWidget.init() actually runs,
					// which - per this plugin's own lazy-load/engagement-
					// trigger behavior above - can happen anywhere from
					// immediately to whenever the visitor first interacts
					// with the page.
					var scanInterval = setInterval( scan, 500 );
					setTimeout( function () {
						clearInterval( scanInterval );
					}, 120000 );
				} )();
				</script>
				<?php
			},
			20
		);
	}

	/**
	 * The real widget's own per-message action row (copy / thumbs up /
	 * thumbs down) is invisible by default and only fades in on hover
	 * of the whole message (Tailwind's "opacity-0 group-hover:opacity-100"),
	 * baked into the compiled JS bundle as literal classNames - there's
	 * no dedicated class to hang a display:none-style override off of,
	 * but that exact Tailwind utility combination is distinctive enough
	 * to target safely with an attribute-substring selector, the same
	 * approach already used for the BETA badge above.
	 *
	 * Reported by a site admin as too easy to miss entirely (no hover on
	 * touch devices at all, and easy to overlook even with a mouse) -
	 * this makes the row always visible, gives it a light background so
	 * it reads as its own control rather than blending into body text,
	 * enlarges the icons, and labels it so its purpose is obvious at a
	 * glance. The label is pure CSS (a ::before on the row, not a real
	 * DOM node), so there's no risk of it being removed or erroring out
	 * when React re-renders this row - the same reason the BETA badge
	 * override above uses CSS rather than a DOM patch.
	 */
	private function enqueue_feedback_visibility_style() {
		if ( self::$feedback_visibility_wired ) {
			return;
		}
		self::$feedback_visibility_wired = true;

		add_action(
			'wp_footer',
			function () {
				?>
				<style>
					.customgpt-widget-wrapper div[class*="group-hover:opacity-100"] {
						opacity: 1 !important;
						background: #FDF1F1;
						border: 1px solid #F3C9C9;
						border-radius: 8px;
						padding: 6px 10px !important;
						gap: 8px !important;
						margin-top: 10px !important;
					}
					.customgpt-widget-wrapper div[class*="group-hover:opacity-100"]::before {
						content: "Was this helpful?";
						font-size: 13px;
						font-weight: 700;
						color: #171717;
						margin-right: 4px;
						white-space: nowrap;
					}
					/*
					 * White circular chips with a visible border, instead of the
					 * plain grey-on-pink glyphs this started as - confirmed via
					 * live getComputedStyle() testing that the flat grey icons
					 * (muted-foreground colour on the #FDF1F1 chip background)
					 * had too little contrast to read as clickable controls at
					 * a glance, which was the user's original complaint even
					 * after the row itself was made permanently visible.
					 */
					.customgpt-widget-wrapper div[class*="group-hover:opacity-100"] button {
						width: 36px !important;
						height: 36px !important;
						border-radius: 999px !important;
						background: #ffffff !important;
						border: 1px solid #E5B8B8 !important;
						color: #171717 !important;
						flex-shrink: 0 !important;
					}
					.customgpt-widget-wrapper div[class*="group-hover:opacity-100"] button svg {
						width: 20px !important;
						height: 20px !important;
					}
					/*
					 * Live-tested widget markup uses a title attribute for
					 * these three buttons ("Copy message" / "Good response" /
					 * "Bad response"), not aria-label - both selectors are kept
					 * so this still applies if a future widget build switches
					 * back to aria-label.
					 */
					.customgpt-widget-wrapper div[class*="group-hover:opacity-100"] button[title="Good response"]:hover,
					.customgpt-widget-wrapper div[class*="group-hover:opacity-100"] button[aria-label="Good response"]:hover {
						background: #1A7F37 !important;
						border-color: #1A7F37 !important;
						color: #ffffff !important;
					}
					.customgpt-widget-wrapper div[class*="group-hover:opacity-100"] button[title="Bad response"]:hover,
					.customgpt-widget-wrapper div[class*="group-hover:opacity-100"] button[aria-label="Bad response"]:hover {
						background: #C4302B !important;
						border-color: #C4302B !important;
						color: #ffffff !important;
					}
					.customgpt-widget-wrapper div[class*="group-hover:opacity-100"] button[title="Copy message"]:hover,
					.customgpt-widget-wrapper div[class*="group-hover:opacity-100"] button[aria-label="Copy message"]:hover {
						background: #171717 !important;
						border-color: #171717 !important;
						color: #ffffff !important;
					}
					/*
					 * At narrow widths the row wraps (label above, buttons
					 * below) rather than shrinking - but the 3 buttons are
					 * flex items of their own, so without flex-basis:100%
					 * on the label they wrap individually (confirmed live:
					 * the 3rd button broke onto its own line by itself).
					 * Forcing the label to take the full row pushes all 3
					 * buttons onto the next line together, so they always
					 * stay next to each other - verified at 375px and 320px.
					 */
					@media (max-width: 639.98px) {
						.customgpt-widget-wrapper div[class*="group-hover:opacity-100"] {
							flex-wrap: wrap;
						}
						.customgpt-widget-wrapper div[class*="group-hover:opacity-100"]::before {
							flex-basis: 100%;
						}
					}
				</style>
				<?php
			},
			20
		);
	}

	/**
	 * Markdown tables in the widget's responses (e.g. comparison tables
	 * across sectors/personas) use the browser's default table-layout:
	 * auto, which sizes the table to fit its CONTENT, not its container.
	 * The message bubble around it clips overflow (overflow: hidden)
	 * rather than scrolling, so a wide table's right-hand columns were
	 * being cut off outright instead of wrapping - confirmed live via
	 * getComputedStyle() (table rendered at ~847px inside a ~383px
	 * bubble) and reproduced with a live comparison-table response.
	 *
	 * First attempt forced table-layout: fixed at 100% width so columns
	 * split evenly and text wrapped instead of overflowing - that did
	 * stop the cut-off, but for a 3-4 column table inside a ~380px
	 * bubble each column only got ~100-125px, so every cell's text
	 * wrapped to one or two words per line and the whole table's height
	 * exploded (confirmed live: 2291px tall for one real response).
	 * Reported back as still broken, just differently.
	 *
	 * Replaced with the standard responsive-table pattern instead: let
	 * columns size naturally (table-layout: auto) with a sane per-cell
	 * min-width (170px, wide enough for several words per line without
	 * squeezing to single letters), and make the table itself a
	 * horizontally scrollable box (display: block + overflow-x: auto)
	 * when the natural width exceeds the bubble. Nothing is clipped or
	 * cramped - extra columns are a sideways scroll away instead of
	 * stretching the table absurdly tall. Verified live, same real
	 * 3-4 column comparison table: height dropped from 2291px (fixed
	 * layout) to ~1050px, scrollLeft reaches the hidden columns
	 * correctly (scrollWidth - clientWidth matches), and the same
	 * result holds at mobile width (375px).
	 */
	private function enqueue_table_responsive_style() {
		if ( self::$table_responsive_style_wired ) {
			return;
		}
		self::$table_responsive_style_wired = true;

		add_action(
			'wp_footer',
			function () {
				?>
				<style>
					.customgpt-widget-wrapper .prose table {
						display: block !important;
						table-layout: auto !important;
						width: auto !important;
						max-width: 100% !important;
						overflow-x: auto !important;
						-webkit-overflow-scrolling: touch !important;
						scrollbar-width: thin;
					}
					.customgpt-widget-wrapper .prose table td,
					.customgpt-widget-wrapper .prose table th {
						white-space: normal !important;
						min-width: 170px !important;
					}
					.customgpt-widget-wrapper .prose table::-webkit-scrollbar {
						height: 6px;
					}
					.customgpt-widget-wrapper .prose table::-webkit-scrollbar-thumb {
						background: #E5B8B8;
						border-radius: 3px;
					}
				</style>
				<?php
			},
			20
		);
	}

	/**
	 * Patches the real (post-mount) widget's own heading text to match
	 * the Heading Brand/Suffix settings. The SSR placeholder's heading
	 * is plain PHP-rendered markup (see render_hero_placeholder_html())
	 * so it's trivial to make dynamic there, but the real widget's
	 * heading is baked into the compiled JS bundle as literal JSX
	 * (unlike the BETA badge, it has no dedicated class we could target
	 * with a CSS override) - so this patches the actual DOM text nodes
	 * once the real <h1 class="cgpt-hero-title"> exists, and keeps
	 * re-patching if the widget ever re-renders that heading (e.g. on
	 * "New conversation") and would otherwise put the stock "ADAPT
	 * Intelligence" text back.
	 *
	 * Only enqueued at all when the site has actually customized either
	 * value away from the stock defaults - no extra JS for sites that
	 * haven't touched this setting.
	 */
	private function enqueue_heading_patch_behavior() {
		if ( self::$heading_patch_wired ) {
			return;
		}
		if ( 'ADAPT' === $this->get_heading_brand() && 'Intelligence' === $this->get_heading_suffix() ) {
			return;
		}
		self::$heading_patch_wired = true;

		$brand  = $this->get_heading_brand();
		$suffix = $this->get_heading_suffix();

		add_action(
			'wp_footer',
			function () use ( $brand, $suffix ) {
				?>
				<script nowprocket data-no-minify="1">
				( function () {
					var CGPT_HEADING_BRAND = <?php echo wp_json_encode( $brand ); ?>;
					var CGPT_HEADING_SUFFIX = <?php echo wp_json_encode( $suffix ); ?>;

					function patchHeading( h1 ) {
						// Expected children, in order: [0] the colored brand
						// span, [1] a plain text node (" Intelligence"),
						// optionally [2] the .cgpt-beta-badge span - left
						// alone here, handled separately by the BETA Badge
						// setting.
						if ( ! h1 || h1.childNodes.length < 2 ) {
							return;
						}
						var brandNode = h1.childNodes[0];
						var suffixNode = h1.childNodes[1];
						if ( brandNode && brandNode.nodeType === 1 && brandNode.textContent !== CGPT_HEADING_BRAND ) {
							brandNode.textContent = CGPT_HEADING_BRAND;
						}
						var wantedSuffixText = ' ' + CGPT_HEADING_SUFFIX;
						if ( suffixNode && suffixNode.nodeType === 3 && suffixNode.textContent !== wantedSuffixText ) {
							suffixNode.textContent = wantedSuffixText;
						}
					}

					function scanAndPatch( root ) {
						if ( ! root || ! root.querySelectorAll ) {
							return;
						}
						var headings = root.querySelectorAll( 'h1.cgpt-hero-title' );
						for ( var i = 0; i < headings.length; i++ ) {
							patchHeading( headings[ i ] );
						}
					}

					scanAndPatch( document );

					var headingObserver = new MutationObserver( function ( mutations ) {
						for ( var i = 0; i < mutations.length; i++ ) {
							var m = mutations[ i ];
							if ( m.target && m.target.nodeType === 1 && m.target.matches && m.target.matches( 'h1.cgpt-hero-title' ) ) {
								patchHeading( m.target );
							}
							if ( m.addedNodes ) {
								for ( var j = 0; j < m.addedNodes.length; j++ ) {
									var node = m.addedNodes[ j ];
									if ( node.nodeType !== 1 ) {
										continue;
									}
									if ( node.matches && node.matches( 'h1.cgpt-hero-title' ) ) {
										patchHeading( node );
									}
									scanAndPatch( node );
								}
							}
						}
					} );
					headingObserver.observe( document.body, { childList: true, subtree: true, characterData: true } );
				} )();
				</script>
				<?php
			},
			20
		);
	}

	/**
	 * Best-effort lookup of a media library attachment matching the
	 * given citation title (e.g. "CIO-Persona-Profile-v.2.pdf" as shown
	 * in the citations list). Tries the exact filename first; if
	 * that's not found, retries a couple of normalized variants of the
	 * same base name against a few common office-document extensions
	 * before giving up. Every individual attempt is still an exact
	 * filename match, never fuzzy - this only widens which exact
	 * filename string gets tried, not how loosely each one matches.
	 *
	 * Two independent reasons a citation's title can fail to match the
	 * file actually sitting in this site's media library, both
	 * confirmed against real citations:
	 *
	 * - Format: CustomGPT citations are sometimes a PDF exported
	 *   specifically for upload there, while the file in the media
	 *   library is still the original source format it was converted
	 *   from (e.g. the source PPTX).
	 * - Spelling: CustomGPT's title is the document's own title as
	 *   uploaded there - often still a human-readable name with spaces
	 *   and mixed case (e.g. "Sector Outlook Healthcare 2026.pdf") -
	 *   while WordPress sanitizes filenames on upload (lowercases,
	 *   strips accents, replaces spaces/punctuation with hyphens), so
	 *   the exact same document can end up stored as
	 *   "sector-outlook-healthcare-2026.pdf". A straight exact-string
	 *   match between the two never succeeds even though it's clearly
	 *   the same file.
	 *
	 * Returns null - leaving the citation's original CustomGPT url (and
	 * title) untouched - if nothing matches at all, or the title
	 * doesn't look like a real filename. On a match, returns an array
	 * with both the local 'url' and the 'filename' that actually
	 * matched - the caller uses the latter to correct the displayed
	 * title too when a fallback was what matched (e.g. a citation
	 * titled "CFOs-Budget-Playbook.pdf" that only matched
	 * "cfos-budget-playbook.pptx" in the media library should say that
	 * in the widget too, not still claim to be "CFOs-Budget-Playbook.pdf").
	 */
	private function find_local_media_url_by_filename( $filename ) {
		$filename = trim( (string) $filename );
		if ( '' === $filename || false === strpos( $filename, '.' ) ) {
			return null;
		}

		$dot          = strrpos( $filename, '.' );
		$base_name    = substr( $filename, 0, $dot );
		$original_ext = strtolower( substr( $filename, $dot + 1 ) );

		// sanitize_file_name() is the same normalization WordPress
		// itself applies to a filename on upload (spaces/punctuation
		// to hyphens, accents stripped) but - unlike WordPress's own
		// upload flow - doesn't force lowercase, so a lowercased copy
		// is tried too; between the two, this matches a sanitized
		// filename regardless of whether the file in the library
		// happens to keep its original casing or not. Order matters:
		// the untouched title is tried first so an exact match (the
		// common case) is also the first one checked against the
		// batch-query results below, and duplicates are dropped so a
		// title that's already fully lowercase/hyphenated (no
		// normalization needed) doesn't repeat the same candidate.
		$sanitized_base   = sanitize_file_name( $base_name );
		$lowercased_base  = strtolower( $sanitized_base );
		$base_name_variants = array_unique( array( $base_name, $sanitized_base, $lowercased_base ) );

		// "ADAPT_" prefix: files on this site are often stored with an
		// "ADAPT_" prefix that the CustomGPT copy of the same document
		// doesn't have, or the other way round - confirmed live: the
		// citation "Government_Persona_Profile_2026.pdf" is
		// "ADAPT_Government_Persona_Profile_2026.pdf" in the media
		// library. So each variant is also tried with "ADAPT_" and
		// "ADAPT-" added, and with an existing ADAPT prefix removed.
		// Tried after the unprefixed variants, so an exact match still
		// wins whenever one exists.
		$prefixed_variants = array();
		foreach ( $base_name_variants as $variant ) {
			if ( preg_match( '/^adapt[_-]+(.+)$/i', $variant, $m ) ) {
				$prefixed_variants[] = $m[1];
			} else {
				$prefixed_variants[] = 'ADAPT_' . $variant;
				$prefixed_variants[] = 'ADAPT-' . $variant;
				$prefixed_variants[] = 'adapt_' . $variant;
				$prefixed_variants[] = 'adapt-' . $variant;
			}
		}
		$base_name_variants = array_values( array_unique( array_merge( $base_name_variants, $prefixed_variants ) ) );

		// Trailing year: the CustomGPT copy can carry an edition year the
		// file on this site doesn't - confirmed live: the citation
		// "CFO-Persona-Profile-2025.pdf" is "CFO-Persona-Profile.pdf"
		// (uploaded June 2025) in the media library. Each variant is
		// also tried with a trailing "-2025" / "_2025" / " 2025"
		// removed, as the very last resort. Because a different edition
		// of the same report could share the undated name, such a match
		// only counts if the file sits in that same year's uploads
		// folder (e.g. "2025/06/"); see $candidate_years below.
		$year_variants = array();
		foreach ( $base_name_variants as $variant ) {
			if ( preg_match( '/^(.+?)[\s_-]+((?:19|20)\d{2})$/', $variant, $m ) ) {
				$year_variants[ $m[1] ] = $m[2];
			}
		}

		$extensions = array_unique(
			array_merge( array( $original_ext ), array( 'pdf', 'pptx', 'ppt', 'docx', 'doc' ) )
		);

		// Every (base name variant, extension) combination this
		// citation could plausibly match as, in priority order -
		// $base_name_variants and $extensions together can be a few
		// dozen candidate filenames (name variants, with and without
		// the ADAPT prefix, times 6 extensions). These used to be checked
		// with one database round trip each (find_attachment_url_by_
		// exact_filename(), removed below), up to 18 sequential
		// queries for a single citation with no local match at all -
		// the common case for a citation that was never uploaded to
		// this site's media library to begin with. On a real site
		// that's 18 network round trips to the database for every
		// such citation, which is what made citations with many
		// sources painfully slow to populate (see the transient caching
		// in proxy_citation_request() for the repeat-view half of that
		// fix; this is the first-view half).
		// All candidates are now looked up together in a single query
		// instead, and the first one (in priority order) that the
		// query actually matched wins - identical matching behaviour,
		// one database round trip no matter how many variants there
		// are to try.
		$candidates      = array();
		$candidate_years = array(); // year-stripped candidate => year its upload folder must match.
		foreach ( $base_name_variants as $candidate_base ) {
			foreach ( $extensions as $candidate_ext ) {
				$candidates[] = $candidate_base . '.' . $candidate_ext;
			}
		}
		foreach ( $year_variants as $candidate_base => $year ) {
			foreach ( $extensions as $candidate_ext ) {
				$candidate = $candidate_base . '.' . $candidate_ext;
				if ( ! in_array( $candidate, $candidates, true ) ) {
					$candidates[]                  = $candidate;
					$candidate_years[ $candidate ] = $year;
				}
			}
		}
		$candidates = array_values( array_unique( $candidates ) );

		$matched_attachment_ids = $this->find_attachment_ids_by_exact_filenames( $candidates );

		foreach ( $candidates as $candidate_filename ) {
			if ( empty( $matched_attachment_ids[ $candidate_filename ] ) ) {
				continue;
			}
			$attachment_id = $matched_attachment_ids[ $candidate_filename ];
			// Skip a media library record whose file is no longer on
			// disk. Confirmed live: reports moved into protected-reports/
			// can leave their original attachment record behind (e.g.
			// "2023/07/ADAPT-Research-Market-Trend-Report-Use-Data-to-
			// Determine-the-Actions-with-WalkMe.pdf"), still pointing at
			// the old path, which 404s. Linking to it is worse than
			// leaving the citation alone.
			$attached_file = get_attached_file( $attachment_id );
			if ( ! $attached_file || ! file_exists( $attached_file ) ) {
				continue;
			}
			if ( isset( $candidate_years[ $candidate_filename ] )
				&& false === strpos( str_replace( '\\', '/', $attached_file ), '/' . $candidate_years[ $candidate_filename ] . '/' ) ) {
				continue;
			}
			$url = wp_get_attachment_url( $attachment_id );
			if ( $url ) {
				return array(
					'url'      => $url,
					'filename' => $candidate_filename,
				);
			}
		}

		// No live media library match: look for the same file directly
		// in the protected-reports folder, where gated reports are kept
		// (and where report posts' own download links point). A match
		// there goes through the signed-preview flow like any other
		// gated citation (see GATED_UPLOADS_PATH_MARKER).
		$uploads = wp_get_upload_dir();
		if ( empty( $uploads['error'] ) && ! empty( $uploads['basedir'] ) && ! empty( $uploads['baseurl'] ) ) {
			foreach ( $candidates as $candidate_filename ) {
				// Year-stripped candidates are never used here: files in
				// protected-reports/ have no year folder to confirm the
				// edition against.
				if ( '' === $candidate_filename || isset( $candidate_years[ $candidate_filename ] ) || false !== strpos( $candidate_filename, '/' ) || false !== strpos( $candidate_filename, '\\' ) ) {
					continue;
				}
				if ( file_exists( trailingslashit( $uploads['basedir'] ) . 'protected-reports/' . $candidate_filename ) ) {
					return array(
						'url'      => trailingslashit( $uploads['baseurl'] ) . 'protected-reports/' . rawurlencode( $candidate_filename ),
						'filename' => $candidate_filename,
					);
				}
			}
		}

		return null;
	}

	/**
	 * Batched version of what used to be find_attachment_url_by_exact_
	 * filename() - looks up every candidate filename find_local_media_
	 * url_by_filename() wants to try in one database round trip instead
	 * of one query per candidate (see the comment there for why that
	 * mattered). Matches the _wp_attached_file postmeta (the real
	 * on-disk filename, e.g. "2026/08/CIO-Persona-Profile-v.2.pdf")
	 * rather than the post title, since WordPress sanitizes/spaces-to-
	 * dashes post titles on upload but keeps the real filename intact.
	 *
	 * Matches only on a real path boundary for each candidate - either
	 * the whole stored value (a file uploaded with no year/month
	 * subfolder) or right after a "/" (e.g. "2026/08/<filename>") -
	 * not just any suffix. A plain "%filename" LIKE would also match
	 * an unrelated, longer filename that merely happens to end with
	 * this one (e.g. "XYZ-CIO-Persona-Profile-v.2.pdf").
	 *
	 * Returns an array of candidate filename => attachment post ID,
	 * containing only the candidates that actually matched something.
	 * If more than one attachment matches the same candidate (the same
	 * filename genuinely uploaded more than once, e.g. into different
	 * month folders), the most recently uploaded one wins - WordPress
	 * already renames on collision instead of silently overwriting, so
	 * two distinct attachments sharing an exact filename are either an
	 * intentional re-upload/replacement (newest is correct) or a
	 * coincidence (arbitrary either way, and newest is the least
	 * surprising default).
	 */
	private function find_attachment_ids_by_exact_filenames( array $filenames ) {
		global $wpdb;

		if ( empty( $filenames ) ) {
			return array();
		}

		$in_placeholders  = implode( ', ', array_fill( 0, count( $filenames ), '%s' ) );
		$like_placeholders = implode(
			' OR ',
			array_fill( 0, count( $filenames ), 'meta_value LIKE %s' )
		);

		$params = $filenames;
		foreach ( $filenames as $filename ) {
			$params[] = '%/' . $wpdb->esc_like( $filename );
		}

		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT post_id, meta_value FROM {$wpdb->postmeta}
				WHERE meta_key = '_wp_attached_file'
				AND ( meta_value IN ($in_placeholders) OR $like_placeholders )
				ORDER BY post_id DESC",
				$params
			)
		);

		$matches = array();
		if ( $rows ) {
			foreach ( $filenames as $filename ) {
				foreach ( $rows as $row ) {
					$meta_value = (string) $row->meta_value;
					$is_match   = ( $meta_value === $filename )
						|| ( substr( $meta_value, -( strlen( $filename ) + 1 ) ) === '/' . $filename );
					if ( $is_match ) {
						// $rows is already ORDER BY post_id DESC, so
						// the first row seen per filename is the most
						// recently uploaded attachment.
						$matches[ $filename ] = (int) $row->post_id;
						break;
					}
				}
			}
		}

		return $matches;
	}

	/**
	 * Office documents (PowerPoint/Word) don't render natively in a
	 * browser tab the way a PDF does - opening the raw file URL would
	 * just force a download instead of letting the visitor view it,
	 * same problem this whole citation-rewriting feature exists to
	 * avoid. There's no practical way to convert these to PDF
	 * server-side here (no LibreOffice or equivalent on typical
	 * WordPress hosting, and even where available a real conversion
	 * takes several seconds and would need its own caching layer) - so
	 * instead this routes the URL through Microsoft's free, public
	 * Office Online viewer, which renders the file inline in the
	 * browser given just its public URL. No conversion, no caching, no
	 * extra infrastructure - only changes behavior for the non-PDF
	 * fallback formats; an actual PDF match is returned as-is, since
	 * browsers already render those natively.
	 *
	 * Requires the file's URL to be reachable from the public internet
	 * (Microsoft's servers have to be able to fetch it) - won't work if
	 * this site sits behind an IP allowlist, HTTP Basic Auth, or
	 * similar staging-only access restriction.
	 */
	private function maybe_wrap_in_office_viewer( $url, $filename ) {
		$ext = strtolower( pathinfo( $filename, PATHINFO_EXTENSION ) );
		if ( ! in_array( $ext, array( 'pptx', 'ppt', 'docx', 'doc' ), true ) ) {
			return $url;
		}
		return 'https://view.officeapps.live.com/op/view.aspx?src=' . rawurlencode( $url );
	}

	/**
	 * Marks which uploads subfolder is deliberately, permanently blocked
	 * at the webserver level (an unconditional .htaccess deny-all under
	 * /wp-content/uploads/protected-reports/ - confirmed live: it 403s
	 * every request, including a logged-in administrator's, for both a
	 * direct link and a view.officeapps.live.com-wrapped one). That block
	 * is intentional, not a bug: these reports are meant to be gated by
	 * membership, not merely by being logged in.
	 *
	 * The problem this constant exists to fix: when one of these PDFs
	 * was ingested into the CustomGPT agent via a website crawl (as
	 * opposed to being added as its own File Upload with "Kept for
	 * viewing" on), its citation's "url" ends up pointing straight at
	 * this blocked path - so "Preview file" 403s for every visitor,
	 * including admins, before ever reaching any membership check at
	 * all. proxy_citation_request() leaves a citation whose local-media
	 * match falls under this marker as its plain, un-wrapped URL (see
	 * that method's own comment), and
	 * enqueue_gated_preview_override_script() below is what actually
	 * fixes the 403: it recognises this same marker in the widget's
	 * "Preview file" link at click time, in the visitor's own browser,
	 * and mints a short-lived signed preview URL through the theme's
	 * real membership check (functions.php's adapt_mint_preview_token
	 * AJAX action) instead of following the blocked link directly.
	 *
	 * An earlier version of this fix instead tried to rewrite these
	 * citations server-side to the theme's existing ?adapt_download=
	 * <post_id> link (a DOWNLOAD, not a preview) - replaced by the
	 * approach above once the theme grew a real signed-preview-token
	 * endpoint purpose-built for this.
	 */
	const GATED_UPLOADS_PATH_MARKER = '/uploads/protected-reports/';

	/**
	 * Fetches a single citation's details - a small, ordinary JSON
	 * response, not a stream - and, when its title matches a filename
	 * in this site's media library, rewrites the "url" field so the
	 * widget's "View source" link points at that local, publicly
	 * downloadable file instead of CustomGPT's own account-gated
	 * preview URL (see find_local_media_url_by_filename() above for
	 * why: anonymous visitors get a 403 on the original URL).
	 *
	 * Deliberately separate from handle_proxy()'s streaming machinery
	 * below - this response needs to be parsed and possibly modified
	 * as a whole, which the character-by-character curl passthrough
	 * used for the chat endpoint isn't set up for, and doesn't need to
	 * be: unlike chat, there's no "typing" effect to preserve here.
	 *
	 * Cached in a transient keyed by project+citation ID. Unlike the
	 * chat endpoints, citation requests are NOT covered by the
	 * fast-proxy accelerator (includes/customgpt-fast-proxy.php only
	 * intercepts "create conversation" and "send message"), so every
	 * citation was paying both WordPress's full admin-ajax bootstrap
	 * cost AND a live, uncached round trip to CustomGPT's API - and a
	 * single response can carry several citations, each fetched as
	 * its own separate request by the widget bundle, so this stacked
	 * up fast and is what made citations visibly slow to appear. A
	 * cited document's title/url essentially never changes once
	 * published, so caching the fully-processed response (after the
	 * local media-library rewrite above, so a cache hit skips those
	 * DB lookups too) for a day is safe and removes the repeat cost
	 * for every reload of the same conversation and every other
	 * visitor who encounters the same citation.
	 */
	private function proxy_citation_request( $url, $api_key, $cache_key ) {
		$cached = get_transient( $cache_key );
		if ( is_array( $cached ) && isset( $cached['code'], $cached['body'] ) ) {
			status_header( (int) $cached['code'] );
			header( 'Content-Type: application/json' );
			echo $cached['body']; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- our own previously-generated JSON, re-served verbatim.
			return;
		}

		$response = wp_remote_get(
			$url,
			array(
				'headers' => array(
					'Authorization' => 'Bearer ' . $api_key,
					'Accept'        => 'application/json',
				),
				'timeout' => 15,
			)
		);

		if ( is_wp_error( $response ) ) {
			status_header( 502 );
			header( 'Content-Type: application/json' );
			echo wp_json_encode(
				array(
					'error'   => 'Proxy request failed',
					'details' => $response->get_error_message(),
				)
			);
			return;
		}

		$code = (int) wp_remote_retrieve_response_code( $response );
		$body = json_decode( wp_remote_retrieve_body( $response ), true );

		if ( 200 === $code && is_array( $body ) && ! empty( $body['data'] ) && is_array( $body['data'] ) && ! empty( $body['data']['title'] ) ) {
			$original_title = (string) $body['data']['title'];
			$match          = $this->find_local_media_url_by_filename( $original_title );
			if ( $match ) {
				// A match under this site's permanently-blocked,
				// membership-gated uploads folder (a citation sourced
				// from a website crawl, rather than a File Upload, can
				// point straight at a file under there) is left as its
				// plain, un-wrapped local URL - never passed through
				// maybe_wrap_in_office_viewer() below, since that .htaccess
				// block is unconditional at the webserver level and 403s
				// an officeapps.live.com-wrapped link exactly the same as
				// a direct one (confirmed live). Instead, the client-side
				// preview-token override script (see
				// enqueue_gated_preview_override_script()) recognises this
				// exact marker in the widget's "Preview file" url at click
				// time, mints a short-lived signed preview URL via the
				// theme's real membership check, and does the Office-
				// viewer wrap itself around THAT signed URL when needed -
				// wrapping the still-blocked URL here would bake the
				// blocked path into the wrapper's own query string, which
				// 403s identically, and would also hide the marker string
				// (URL-encoded inside that query string) from the
				// client-side script's plain substring match.
				$is_gated             = ( false !== strpos( $match['url'], self::GATED_UPLOADS_PATH_MARKER ) );
				$body['data']['url']  = $is_gated ? $match['url'] : $this->maybe_wrap_in_office_viewer( $match['url'], $match['filename'] );
				// Reflect the matched file's actual extension in the
				// displayed title too, so a citation that only matched
				// via the fallback extensions above (e.g. found a
				// .pptx for a citation titled ".pdf") doesn't show a
				// filename that doesn't match what actually opens.
				if ( $match['filename'] !== $original_title ) {
					$body['data']['title'] = $match['filename'];
				}
			}
		}

		$body_text = wp_json_encode( $body );

		if ( 200 === $code ) {
			set_transient( $cache_key, array( 'code' => $code, 'body' => $body_text ), DAY_IN_SECONDS );
		}

		status_header( $code );
		header( 'Content-Type: application/json' );
		echo $body_text; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- our own previously-generated JSON.
	}

	/**
	 * Serves GET /projects/{id}/settings from a short-lived transient
	 * cache when one exists, instead of always round-tripping to
	 * CustomGPT's API. This is the same cache fetch_agent_settings_cached()
	 * already warms on every page load (for the SSR hero placeholder) -
	 * this method is what lets the widget bundle's OWN separate settings
	 * fetch (part of its chat-initialization flow, not the hero display)
	 * benefit from that same warm cache instead of always paying its own
	 * full round trip on top of WordPress's admin-ajax bootstrap cost.
	 * Falls back to a live, uncached fetch/passthrough exactly like
	 * before whenever the cache is empty or expired.
	 */
	private function proxy_settings_request( $url, $api_key, $project_id ) {
		$cache_key = 'customgpt_widget_raw_settings_' . $project_id;
		$cached    = get_transient( $cache_key );
		if ( is_array( $cached ) && isset( $cached['body'] ) ) {
			status_header( 200 );
			header( 'Content-Type: application/json' );
			echo $cached['body']; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- raw upstream API response, cached verbatim from a prior passthrough.
			return;
		}

		$response = wp_remote_get(
			$url,
			array(
				'headers' => array(
					'Authorization' => 'Bearer ' . $api_key,
					'Accept'        => 'application/json',
				),
				'timeout' => 15,
			)
		);

		if ( is_wp_error( $response ) ) {
			status_header( 502 );
			header( 'Content-Type: application/json' );
			echo wp_json_encode(
				array(
					'error'   => 'Proxy request failed',
					'details' => $response->get_error_message(),
				)
			);
			return;
		}

		$code      = (int) wp_remote_retrieve_response_code( $response );
		$body_text = wp_remote_retrieve_body( $response );

		if ( 200 === $code && '' !== $body_text ) {
			set_transient( $cache_key, array( 'body' => $body_text ), 5 * MINUTE_IN_SECONDS );
		}

		status_header( $code );
		header( 'Content-Type: application/json' );
		echo $body_text; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- raw upstream API passthrough.
	}

	/**
	 * usermeta key holding each logged-in WordPress user's running
	 * count of messages sent through the chat widget. Deliberately not
	 * tracked for anonymous visitors - they have no stable WordPress
	 * identity to attach a count to, and this site's traffic is mostly
	 * anonymous, so a visitor-level scheme (cookie/IP-based) was ruled
	 * out as noisy for what this is actually needed for: seeing how
	 * much each logged-in user personally uses the widget.
	 *
	 * Named to match a corresponding MemberPress custom field
	 * ("mepr_" prefix) registered on the site, so this same value is
	 * also visible/filterable through MemberPress/Users Insights
	 * without a second, separately-maintained field.
	 */
	const USAGE_META_KEY = 'mepr_customgpt_counter';

	/**
	 * Increments a user's chat-usage counter by one. Called from
	 * handle_proxy() only after a "send message" call has actually
	 * come back with a 2xx from CustomGPT, so failed sends aren't
	 * counted. Not called at all from the fast-path accelerator
	 * (includes/customgpt-fast-proxy.php) - see the comment there for
	 * why, and how it defers those requests to this normal path
	 * instead so the count stays accurate.
	 *
	 * Uses a plain read-then-write rather than an atomic SQL increment;
	 * under genuinely concurrent messages from the same user this could
	 * in principle under-count by one, which is an acceptable trade-off
	 * for a usage indicator rather than a billing-grade counter.
	 */
	private function record_chat_message( $user_id ) {
		$user_id = (int) $user_id;
		if ( $user_id <= 0 ) {
			return;
		}
		$current = (int) get_user_meta( $user_id, self::USAGE_META_KEY, true );
		update_user_meta( $user_id, self::USAGE_META_KEY, $current + 1 );
	}

	/**
	 * AJAX handler for the floating widget's usage counter - see
	 * maybe_print_floating_widget_script(), which prints the small
	 * inline script that calls this. That widget is CustomGPT's OWN
	 * client-side script talking directly to their API; nothing it
	 * does passes through this plugin's own proxy, so handle_proxy()'s
	 * record_chat_message() call (right after a successful "send
	 * message") never fires for it. The one thing observable from the
	 * host page is the postMessage the iframe sends when a conversation
	 * is created or resumed ("update-conversation-session-id") - tested
	 * live and confirmed it fires once per conversation, NOT once per
	 * message, so this undercounts relative to the self-hosted
	 * [customgpt_chat] widget's per-message count. Reusing the same
	 * USAGE_META_KEY despite that unit mismatch (conversations here,
	 * messages there) was a deliberate choice, not an oversight - there
	 * was no way to get a true per-message signal out of this widget.
	 *
	 * Deliberately its own tiny endpoint rather than folding this into
	 * handle_proxy() - that method's entire structure (streaming curl
	 * passthrough, path parsing, upstream auth) exists to talk to
	 * CustomGPT's API, none of which applies here; this only ever
	 * touches WordPress's own user meta.
	 */
	public function handle_record_floating_usage() {
		check_ajax_referer( 'customgpt_floating_usage', 'nonce' );
		$this->record_chat_message( get_current_user_id() );
		wp_send_json_success();
	}

	/**
	 * The value sent to CustomGPT as external_id on each outgoing
	 * "send message" call (see handle_proxy()), so conversations from
	 * a logged-in WordPress user are attributed to that person in
	 * CustomGPT's own dashboard (Analytics -> Reporting, Ask Me
	 * Anything -> Export Conversations) once CRM Integration is turned
	 * on for the agent there - see render_external_id_mode_field()'s
	 * description. Anonymous visitors always get ''. Capped at 128
	 * characters, matching CustomGPT's own documented limit for this
	 * field.
	 */
	private function get_external_id() {
		return customgpt_widget_get_external_id();
	}

	/**
	 * Adds a "CustomGPT usage" column to wp-admin -> Users.
	 */
	public function add_usage_column( $columns ) {
		$columns['customgpt_usage'] = 'CustomGPT usage';
		return $columns;
	}

	/**
	 * Renders that column's value for a given user row.
	 */
	public function render_usage_column( $value, $column_name, $user_id ) {
		if ( 'customgpt_usage' !== $column_name ) {
			return $value;
		}
		$count = (int) get_user_meta( $user_id, self::USAGE_META_KEY, true );
		return sprintf(
			'%s %s',
			number_format_i18n( $count ),
			1 === $count ? 'message' : 'messages'
		);
	}

	/**
	 * Makes the column clickable to sort by, via sort_users_by_usage()
	 * below.
	 */
	public function make_usage_column_sortable( $columns ) {
		$columns['customgpt_usage'] = 'customgpt_usage';
		return $columns;
	}

	/**
	 * Handles the actual ORDER BY when an admin clicks the sortable
	 * "CustomGPT usage" column header.
	 */
	public function sort_users_by_usage( $query ) {
		if ( 'customgpt_usage' !== $query->get( 'orderby' ) ) {
			return;
		}
		$query->set( 'meta_key', self::USAGE_META_KEY ); // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key -- small admin-only user list, not a public/high-traffic query.
		$query->set( 'orderby', 'meta_value_num' );
	}

	/**
	 * Server-side proxy. Forwards the widget's API calls to
	 * app.customgpt.ai with the real API key attached, and streams the
	 * response straight back (needed for the chat "typing" SSE stream).
	 * The key never leaves the server.
	 */
	public function handle_proxy() {
		$api_key = $this->get_api_key();

		if ( empty( $api_key ) ) {
			status_header( 500 );
			header( 'Content-Type: application/json' );
			echo wp_json_encode( array( 'error' => 'CustomGPT API key is not configured. Set it under Settings -> CustomGPT Chat Widget.' ) );
			exit;
		}

		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- public proxy endpoint, no user state involved.
		$path = isset( $_GET['path'] ) ? wp_unslash( $_GET['path'] ) : '';
		$path = '/' . ltrim( (string) $path, '/' );

		// The widget bundle has two internal HTTP clients. The one used
		// for chat/conversations concatenates apiBaseUrl + endpoint
		// directly. The one used only for agent display info (name,
		// avatar, example questions) always prepends "/api/proxy" first
		// (it was written for the starter-kit's own Next.js app, which
		// has a route at that path). Strip it here so both conventions
		// resolve to the same real CustomGPT endpoint — otherwise every
		// agent-details fetch 404s and the widget silently falls back to
		// generic "Agent {id}" text and default example questions.
		if ( 0 === strpos( $path, '/api/proxy' ) ) {
			$path = substr( $path, strlen( '/api/proxy' ) );
			if ( '' === $path ) {
				$path = '/';
			}
		}

		// A literal "?" can end up inside $_GET['path'] if the widget
		// appended its own query string; split it back out.
		$extra_query = '';
		if ( false !== strpos( $path, '?' ) ) {
			list( $path, $extra_query ) = explode( '?', $path, 2 );
		}

		if ( '/' === $path || '' === trim( $path, '/' ) ) {
			status_header( 400 );
			header( 'Content-Type: application/json' );
			echo wp_json_encode( array( 'error' => 'Missing proxy path.' ) );
			exit;
		}

		$url = CUSTOMGPT_API_BASE . $path;
		if ( $extra_query ) {
			$url .= '?' . $extra_query;
		}

		// Citation "View source" links need to work for anonymous site
		// visitors too, but CustomGPT's own preview URLs
		// (https://app.customgpt.ai/preview/...) require a logged-in
		// CustomGPT account - a visitor without one gets a 403 there.
		// This one specific, non-streaming endpoint is special-cased so
		// its "url" can be swapped for a matching local media-library
		// file when one exists; everything else (in particular the
		// streaming chat endpoint below) is completely untouched.
		if (
			preg_match( '#^/projects/(\d+)/citations/(\d+)$#', $path, $citation_match )
			&& isset( $_SERVER['REQUEST_METHOD'] )
			&& 'GET' === strtoupper( sanitize_text_field( wp_unslash( $_SERVER['REQUEST_METHOD'] ) ) )
		) {
			$citation_cache_key = 'customgpt_widget_citation_' . str_replace( '.', '', CUSTOMGPT_WIDGET_VERSION ) . '_' . $citation_match[1] . '_' . $citation_match[2];
			$this->proxy_citation_request( $url, $api_key, $citation_cache_key );
			exit;
		}

		// GET /projects/{id}/settings is fetched by the widget bundle's
		// own chat-initialization code path (separate from the SSR hero
		// prefetch in fetch_agent_settings_cached(), which now also warms
		// this same cache - see the comment there). Settings data changes
		// rarely, so serving it from a short-lived cache when possible
		// avoids paying a real CustomGPT API round trip on top of
		// WordPress's own admin-ajax bootstrap cost, every single time.
		// Only intercepts this one specific, non-streaming GET endpoint;
		// everything else (in particular the streaming chat endpoint
		// below) is completely untouched.
		if (
			preg_match( '#^/projects/(\d+)/settings$#', $path, $settings_match )
			&& isset( $_SERVER['REQUEST_METHOD'] )
			&& 'GET' === strtoupper( sanitize_text_field( wp_unslash( $_SERVER['REQUEST_METHOD'] ) ) )
		) {
			$this->proxy_settings_request( $url, $api_key, (int) $settings_match[1] );
			exit;
		}

		$method   = isset( $_SERVER['REQUEST_METHOD'] ) ? strtoupper( sanitize_text_field( wp_unslash( $_SERVER['REQUEST_METHOD'] ) ) ) : 'GET';
		$raw_body = file_get_contents( 'php://input' );

		// Per-logged-in-user usage tracking: matches only the "send
		// message" endpoint (not conversation creation), so the count
		// on each user's profile reflects messages sent through the
		// chat widget. Anonymous visitors have no stable WordPress
		// identity to attach a count to, so they're deliberately not
		// tracked here - see record_chat_message(). The actual
		// increment happens further down, only once the upstream call
		// has actually succeeded (see the curl_exec() call below).
		$is_send_message = ( 'POST' === $method ) && (bool) preg_match( '#^/projects/\d+/conversations/[^/]+/messages$#', $path );

		if ( $is_send_message ) {
			$external_id = $this->get_external_id();
			if ( '' !== $external_id ) {
				$url .= ( false === strpos( $url, '?' ) ? '?' : '&' ) . 'external_id=' . rawurlencode( $external_id );
			}
		}

		$content_type = isset( $_SERVER['CONTENT_TYPE'] ) ? sanitize_text_field( wp_unslash( $_SERVER['CONTENT_TYPE'] ) ) : 'application/json';

		$headers = array(
			'Authorization: Bearer ' . $api_key,
			'Accept: application/json, text/event-stream',
		);
		if ( in_array( $method, array( 'POST', 'PUT', 'PATCH' ), true ) ) {
			$headers[] = 'Content-Type: ' . $content_type;
		}

		/*
		 * Disable every layer of output buffering we can reach from PHP,
		 * so streamed chunks reach the browser as they arrive instead of
		 * being held until the whole response is done. This is the
		 * usual reason a "streaming" proxy silently behaves like a
		 * regular request: PHP's own zlib/gzip output compression (which
		 * MUST buffer the entire output before it can compress it),
		 * leftover ob_start() buffers from other WordPress plugins, or
		 * an in-front reverse proxy/CDN buffering by default.
		 *
		 * If chunks still arrive all at once after this, the buffering
		 * is happening somewhere outside PHP entirely - most likely a
		 * CDN (e.g. Cloudflare) or the host's own reverse proxy in front
		 * of PHP-FPM/nginx - and needs to be disabled there for this
		 * admin-ajax.php endpoint specifically.
		 */
		if ( function_exists( 'apache_setenv' ) ) {
			@apache_setenv( 'no-gzip', '1' ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
		}
		@ini_set( 'zlib.output_compression', '0' ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.PHP.IniSet.Risky
		@ini_set( 'output_buffering', 'off' ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.PHP.IniSet.Risky
		@ini_set( 'implicit_flush', '1' ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.PHP.IniSet.Risky
		if ( function_exists( 'apache_setenv' ) === false ) {
			// Also try turning off zlib compression the non-ini_set way,
			// in case it was enabled via php.ini with PHP_INI_SYSTEM
			// scope (ini_set alone can't override that).
			if ( function_exists( 'ini_get' ) && ini_get( 'zlib.output_compression' ) ) {
				@ini_set( 'zlib.output_compression', 'Off' ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.PHP.IniSet.Risky
			}
		}
		while ( ob_get_level() > 0 ) {
			@ob_end_flush(); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
		}
		set_time_limit( 0 );
		header( 'X-Accel-Buffering: no' ); // Tell nginx (direct or via a CDN that honours it) not to buffer this response.
		header( 'Cache-Control: no-cache, no-store, must-revalidate' );

		$headers_sent    = false;
		$sse_padded      = false;
		$response_status = 0;

		// Some CustomGPT agents have "Plan & Act" mode turned on, where
		// POST .../conversations/{id}/messages always 400s with a small,
		// non-streamed JSON body telling the caller to use .../tasks
		// instead. These two track that specific case so the body can be
		// held back (not relayed to the widget) just long enough to check
		// it and, if it matches, transparently retry against .../tasks -
		// see the WRITEFUNCTION below and the handling right after
		// curl_exec( $ch ).
		$is_event_stream = false;
		$plan_act_buffer = '';

		$ch = curl_init( $url );
		curl_setopt_array(
			$ch,
			array(
				CURLOPT_CUSTOMREQUEST  => $method,
				CURLOPT_HTTPHEADER     => $headers,
				CURLOPT_TIMEOUT        => 120,
				CURLOPT_HEADERFUNCTION => function ( $curl_handle, $header_line ) use ( &$headers_sent, &$sse_padded, &$response_status, &$is_event_stream ) {
					if ( 0 === stripos( $header_line, 'HTTP/' ) && preg_match( '#HTTP/\S+\s+(\d+)#', $header_line, $m ) ) {
						$response_status = (int) $m[1];
						status_header( $response_status );
					}

					if ( 0 === stripos( $header_line, 'content-type:' ) ) {
						header( trim( $header_line ) );
						if ( false !== stripos( $header_line, 'text/event-stream' ) ) {
							$is_event_stream = true;
							header( 'Cache-Control: no-cache' );
							header( 'Connection: keep-alive' );

							// Only now do we know for certain the upstream
							// is actually sending SSE, so it's safe to pad:
							// some buffering layers (proxies, occasionally
							// browsers) hold onto the first response chunk
							// until a minimum byte threshold is reached.
							// An SSE comment line (leading colon) is inert
							// to any spec-compliant client.
							//
							// Confirmed live on this site: repeated spaces
							// compress down to almost nothing under gzip, so
							// they never actually fill nginx's own gzip
							// output buffer - every PHP-level anti-buffering
							// call above this can't stop nginx's OWN gzip
							// module from holding the entire response until
							// that buffer is full, which is exactly why the
							// whole SSE answer was arriving as a single
							// chunk instead of streaming, regardless of any
							// of this proxy's own flush() calls. Random
							// bytes compress at roughly 1:1, so pushing 64KB
							// of them through forces at least that much
							// through gzip's buffer immediately, which
							// should trigger an early flush under most
							// default nginx gzip_buffers configurations
							// without needing server-level access. The
							// correct real fix is still excluding
							// text/event-stream from gzip_types at the
							// nginx level - this is a best-effort mitigation
							// for when that isn't available yet.
							if ( ! $sse_padded ) {
								echo ':' . base64_encode( random_bytes( 65536 ) ) . "\n\n"; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- SSE comment padding, not user data.
								flush();
								$sse_padded = true;
							}
						}
						$headers_sent = true;
					}

					return strlen( $header_line );
				},
				CURLOPT_WRITEFUNCTION  => function ( $curl_handle, $chunk ) use ( &$plan_act_buffer, &$response_status, &$is_event_stream, $is_send_message ) {
					if ( $is_send_message && ! $is_event_stream && 400 === $response_status ) {
						$plan_act_buffer .= $chunk;
						return strlen( $chunk );
					}
					echo $chunk; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- raw upstream API passthrough (JSON / SSE).
					flush();
					return strlen( $chunk );
				},
			)
		);

		if ( in_array( $method, array( 'POST', 'PUT', 'PATCH' ), true ) && '' !== $raw_body ) {
			curl_setopt( $ch, CURLOPT_POSTFIELDS, $raw_body );
		}

		// Diagnostic only: splits "how long did WordPress itself take to
		// get here" from "how long did the upstream CustomGPT API take" -
		// the two very different possible explanations for a slow proxy
		// call. REQUEST_TIME_FLOAT is set by PHP at the very start of the
		// request, before admin-ajax.php has loaded WordPress core, every
		// active plugin, and the theme - all of which run before this
		// function is ever called - so this header captures that entire
		// cost, not just time spent inside this method. Cheap enough
		// (one subtraction) to leave in permanently rather than gate
		// behind a flag; safe to remove once the current investigation is
		// done if it's no longer useful.
		if ( isset( $_SERVER['REQUEST_TIME_FLOAT'] ) ) {
			header( 'X-CGPT-Bootstrap-Ms: ' . round( ( microtime( true ) - (float) $_SERVER['REQUEST_TIME_FLOAT'] ) * 1000 ) );
		}

		curl_exec( $ch );

		if ( curl_errno( $ch ) && ! $headers_sent ) {
			status_header( 502 );
			header( 'Content-Type: application/json' );
			echo wp_json_encode(
				array(
					'error'   => 'Proxy request failed',
					'details' => curl_error( $ch ),
				)
			);
		}

		// Transparent "Plan & Act" fallback: if what we held back above
		// turns out to actually be that specific error, run the prompt
		// through CustomGPT's real Plan & Act flow instead (POST
		// /projects/{id}/tasks, then poll /projects/{id}/tasks/{taskId}
		// until it finishes - confirmed live against the STAGING agent;
		// this is a completely different, non-streaming, poll-based API
		// with no conversation/session id of its own, NOT a same-shaped
		// endpoint at the same path with "tasks" swapped in for
		// "messages") and translate its result into the same small SSE
		// vocabulary the widget bundle already understands
		// (data: {"content":...}/{"citations":...} chunks, ended by a
		// literal "event: finish" line - see run_plan_act_task() for
		// where that vocabulary comes from). Anything else buffered for
		// the same reason (a 400 for some other cause) is relayed
		// through unchanged, so this can't swallow a real error.
		$plan_act_task_succeeded = false;
		if ( $is_send_message && '' !== $plan_act_buffer ) {
			$decoded_error     = json_decode( $plan_act_buffer, true );
			$is_plan_act_error = is_array( $decoded_error )
				&& isset( $decoded_error['data']['message'] )
				&& false !== stripos( (string) $decoded_error['data']['message'], 'Plan & Act' )
				&& false !== stripos( (string) $decoded_error['data']['message'], '/tasks' );

			if ( $is_plan_act_error && preg_match( '#^/projects/(\d+)/#', $path, $project_match ) ) {
				$decoded_request = json_decode( (string) $raw_body, true );
				$prompt          = is_array( $decoded_request ) && isset( $decoded_request['prompt'] ) ? (string) $decoded_request['prompt'] : '';

				$plan_act_task_succeeded = $this->run_plan_act_task( (int) $project_match[1], $prompt, $api_key );
			} else {
				// Not the Plan & Act case after all (or the path didn't
				// contain a project id, which should never happen for a
				// send-message call) - relay the buffered error through
				// exactly as the non-buffered path always has.
				echo $plan_act_buffer; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- raw upstream API passthrough (JSON).
				flush();
			}
		}

		if ( $plan_act_task_succeeded || ( $is_send_message && $response_status >= 200 && $response_status < 300 ) ) {
			$this->record_chat_message( get_current_user_id() );
		}

		curl_close( $ch );
		exit;
	}

	/**
	 * Runs one prompt through CustomGPT's Plan & Act task API and
	 * streams the result to the browser using the same small SSE
	 * vocabulary the widget bundle's own stream parser already knows
	 * (confirmed by reading dist/widget/customgpt-widget.b16.min.js
	 * directly, not guessed): a line "data: " followed by a JSON object
	 * with a "content" and/or "citations" key is appended to the
	 * in-progress reply, and a literal "event: finish" line ends it.
	 * That is a different, much smaller vocabulary than the real
	 * Plan & Act task JSON this method is reading on the other end (see
	 * below) - this method's whole job is translating one into the
	 * other.
	 *
	 * Plan & Act tasks are NOT a drop-in replacement for the normal
	 * "send message" endpoint - confirmed live against the STAGING
	 * agent (project 101914) before writing this method, not assumed
	 * from the error text alone:
	 *   - POST /projects/{id}/tasks takes only a "prompt" (and some
	 *     optional fields this plugin doesn't need); it does NOT take a
	 *     conversation/session id at all, so a Plan & Act reply is
	 *     never attached to the widget's existing conversation the way
	 *     a normal message is.
	 *   - It responds immediately (202) with just a task id
	 *     ({"data":{"id":...}}), not an answer.
	 *   - The answer only shows up from polling
	 *     GET /projects/{id}/tasks/{taskId}, which returns any new
	 *     "events" since the last poll while status is "processing"
	 *     (progress text arrives token-by-token as {"type":"progress",
	 *     "data":{"message":...}} events, which this method forwards to
	 *     the widget as they arrive so the reply still appears to
	 *     stream), and once status is "completed" also returns a
	 *     {"type":"finish","data":{"response":...,"citations":[...]}}
	 *     event carrying the full final text and citation ids - the
	 *     citation ids are plain integers, the same shape the existing
	 *     citation "View source" proxying elsewhere in this file already
	 *     expects, so citations on a Plan & Act answer work the same way
	 *     for free. A completed task's result is consumed the first time
	 *     it's read (confirmed: polling again afterwards 404s), so this
	 *     method is careful to use what a poll returns immediately
	 *     rather than re-fetching it.
	 *
	 * @param int    $project_id CustomGPT agent/project id.
	 * @param string $prompt     The user's message text.
	 * @param string $api_key    CustomGPT API key (same one handle_proxy() uses).
	 * @return bool True if the task reached "completed" and produced a reply.
	 */
	private function run_plan_act_task( $project_id, $prompt, $api_key ) {
		// The original /messages call's header callback already called
		// status_header( 400 ) the instant CustomGPT's rejection arrived
		// (that happens before we know whether we are even going to end
		// up here) - nothing has been echoed since, so it is still safe
		// to override. Skipping this would ship a 200-shaped SSE reply
		// under a 400 status code, and the widget bundle checks
		// response.ok before it ever calls getReader() on the body - so
		// without this, every Plan & Act answer this method builds would
		// be silently discarded unread, never a cosmetic-only mismatch.
		status_header( 200 );
		header( 'Content-Type: text/event-stream' );
		header( 'Cache-Control: no-cache' );
		header( 'Connection: keep-alive' );
		// Same reasoning as the SSE padding in handle_proxy() itself -
		// forces an early flush through any gzip buffering still sitting
		// in front of this response.
		echo ':' . base64_encode( random_bytes( 65536 ) ) . "\n\n"; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- SSE comment padding, not user data.
		flush();

		$send_chunk = function ( $payload ) {
			echo 'data: ' . wp_json_encode( $payload ) . "\n\n"; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- JSON built from trusted values (our own encode), not raw passthrough here.
			flush();
		};
		$send_finish = function () {
			echo "event: finish\ndata:\n\n";
			flush();
		};

		$headers = array(
			'Authorization: Bearer ' . $api_key,
			'Accept: application/json',
			'Content-Type: application/json',
		);

		$create_ch = curl_init( CUSTOMGPT_API_BASE . '/projects/' . $project_id . '/tasks' );
		curl_setopt_array(
			$create_ch,
			array(
				CURLOPT_CUSTOMREQUEST => 'POST',
				CURLOPT_HTTPHEADER    => $headers,
				CURLOPT_POSTFIELDS    => wp_json_encode( array( 'prompt' => $prompt ) ),
				CURLOPT_RETURNTRANSFER => true,
				CURLOPT_TIMEOUT       => 30,
			)
		);
		$create_response = curl_exec( $create_ch );
		$create_errno     = curl_errno( $create_ch );
		curl_close( $create_ch );

		$task_id = null;
		if ( ! $create_errno && is_string( $create_response ) ) {
			$decoded_create = json_decode( $create_response, true );
			$task_id        = $decoded_create['data']['id'] ?? null;
		}

		if ( empty( $task_id ) ) {
			$send_chunk( array( 'content' => "Sorry, I couldn't start that task just now. Please try again in a moment." ) );
			$send_finish();
			return false;
		}

		$poll_url          = CUSTOMGPT_API_BASE . '/projects/' . $project_id . '/tasks/' . rawurlencode( (string) $task_id );
		$poll_headers      = array(
			'Authorization: Bearer ' . $api_key,
			'Accept: application/json',
		);
		$any_content_sent  = false;
		$citations         = array();
		$succeeded         = false;
		$task_status       = null;
		$deadline          = time() + 170; // Generous, but bounded - see class docblock reasoning above on why this can't just be the normal endpoint's own 120s curl timeout (there's no single upstream call here to attach that timeout to).

		while ( time() < $deadline ) {
			$poll_ch = curl_init( $poll_url );
			curl_setopt_array(
				$poll_ch,
				array(
					CURLOPT_HTTPHEADER     => $poll_headers,
					CURLOPT_RETURNTRANSFER => true,
					CURLOPT_TIMEOUT        => 15,
				)
			);
			$poll_response = curl_exec( $poll_ch );
			$poll_errno    = curl_errno( $poll_ch );
			curl_close( $poll_ch );

			if ( $poll_errno || ! is_string( $poll_response ) ) {
				usleep( 1500000 );
				continue;
			}

			$decoded_poll = json_decode( $poll_response, true );
			$task_status  = $decoded_poll['data']['status'] ?? null;
			$events       = $decoded_poll['data']['events'] ?? array();

			if ( is_array( $events ) ) {
				foreach ( $events as $event ) {
					$event_type = $event['type'] ?? '';
					$event_data = $event['data'] ?? array();

					if ( 'progress' === $event_type && '' !== (string) ( $event_data['message'] ?? '' ) ) {
						$send_chunk( array( 'content' => (string) $event_data['message'] ) );
						$any_content_sent = true;
					} elseif ( 'finish' === $event_type ) {
						$citations = is_array( $event_data['citations'] ?? null ) ? $event_data['citations'] : array();
						// Only used as a fallback for the (so far unseen
						// in testing, but not impossible) case where a
						// task completes without ever emitting a single
						// "progress" event - otherwise this would
						// duplicate the reply, since "finish"'s own
						// "response" field is the SAME full text the
						// "progress" events already streamed piece by
						// piece, confirmed by diffing the two during
						// testing.
						if ( ! $any_content_sent && '' !== (string) ( $event_data['response'] ?? '' ) ) {
							$send_chunk( array( 'content' => (string) $event_data['response'] ) );
							$any_content_sent = true;
						}
					}
					// Other event types seen in testing ("task", "todo")
					// are Plan & Act's own progress/artifact bookkeeping,
					// not reply text - intentionally not forwarded.
				}
			}

			if ( 'completed' === $task_status ) {
				$succeeded = true;
				break;
			}

			if ( 'failed' === $task_status ) {
				if ( ! $any_content_sent ) {
					$send_chunk( array( 'content' => "Sorry, I wasn't able to complete that request. Please try again." ) );
				}
				break;
			}

			if ( 'awaiting_tool_results' === $task_status ) {
				// This agent's current Actions don't define any
				// function-calling tools (confirmed in the dashboard),
				// so this shouldn't come up in practice - but this proxy
				// has no sandboxed tool-execution capability to answer
				// it with regardless, so fail gracefully rather than
				// hang until the 2-hour window CustomGPT holds it open
				// for expires.
				$send_chunk( array( 'content' => 'Sorry, this request needs a tool this chat widget doesn\'t support yet.' ) );
				break;
			}

			usleep( 1500000 );
		}

		if ( ! $succeeded && 'completed' !== ( $task_status ?? null ) && time() >= $deadline ) {
			$send_chunk( array( 'content' => 'Sorry, this is taking longer than expected. Please try again.' ) );
		}

		if ( ! empty( $citations ) ) {
			$send_chunk( array( 'citations' => $citations ) );
		}

		$send_finish();

		return $succeeded;
	}
}

new CustomGPT_Chat_Widget_Plugin();
