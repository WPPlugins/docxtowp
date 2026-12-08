<?php
/**
 * Import SEO check: ten SEO basics, one point each, so "7/10" means seven passed (1.5.3).
 *
 * Shown on the preview screen (re-scored on the server as fields are edited,
 * see dtpost_ajax_seo_check() and assets/admin-v2.js) and on the success screen.
 *
 * It is not Yoast's or Rank Math's analysis and does not try to be: it checks
 * what an import controls, before the post is in the editor. The card says
 * so, so nobody sees 7/10 here and an orange light in Yoast and thinks one of
 * them is broken.
 *
 * Every check runs and every result is shown. Nothing is held back for Pro.
 * Free has no SEO title, meta description or keyphrase fields, so those come
 * from Yoast SEO or Rank Math once the post is saved, and the hints say where
 * to set them.
 *
 * ── The rules ───────────────────────────────────────────────────────────────
 *
 * The same thresholds as DocxToWP Pro's DWP_SEO_Check and the SEO checker on
 * docxtowp.com. Change one, change all of them.
 *
 *   1. seo_title      SEO title (or the post title) 30–60 characters
 *   2. meta           Meta description 120–160 characters
 *   3. slug           Slug of 1–5 words, 75 characters at most
 *   4. kw_title       Focus keyphrase set, and in the SEO title
 *   5. kw_intro       Focus keyphrase in the first paragraph or the meta description
 *   6. length         300 words or more
 *   7. headings       At least one H2, and no level skipped (H2 then H4)
 *   8. alt            Every image has alt text (passes with no images)
 *   9. internal_link  At least one link to this site
 *  10. indexable      Search engines allowed: the site's Reading setting, and
 *                     no noindex on the post
 *
 * @package DocxToPost
 */

defined( 'ABSPATH' ) || exit;

class DTPost_SEO_Check {

	public const TITLE_MIN  = 30;
	public const TITLE_MAX  = 60;
	public const META_MIN   = 120;
	public const META_MAX   = 160;
	public const SLUG_WORDS = 5;
	public const SLUG_MAX   = 75;
	public const WORDS_MIN  = 300;

	/** Yoast SEO or Rank Math is active, so there is somewhere to set a meta description and keyphrase. */
	public static function has_seo_plugin(): bool {
		return defined( 'WPSEO_VERSION' ) || defined( 'RANK_MATH_VERSION' ) || class_exists( 'RankMath' );
	}

	/**
	 * Runs the ten checks.
	 *
	 * @param array{title?:string,seo_title?:string,seo_description?:string,keyphrase?:string,slug?:string,content?:string,noindex?:bool,site_public?:bool,home?:string} $in
	 * @return array{score:int,total:int,checks:array<int, array{id:string,label:string,pass:bool,hint:string}>}
	 */
	public static function run( array $in ): array {
		$seo_title = trim( (string) ( $in['seo_title'] ?? '' ) );
		if ( '' === $seo_title ) {
			$seo_title = trim( (string) ( $in['title'] ?? '' ) );
		}
		$meta    = trim( (string) ( $in['seo_description'] ?? '' ) );
		$kw      = self::norm( (string) ( $in['keyphrase'] ?? '' ) );
		$slug    = trim( (string) ( $in['slug'] ?? '' ) );
		$content = (string) ( $in['content'] ?? '' );
		$home    = (string) ( $in['home'] ?? ( function_exists( 'home_url' ) ? home_url( '/' ) : '' ) );
		$public  = (bool) ( $in['site_public'] ?? ( '0' !== (string) get_option( 'blog_public', '1' ) ) );

		// Where a meta description or keyphrase is set, for a hint that says so.
		$where = self::has_seo_plugin()
			? __( 'Set it in Yoast SEO or Rank Math in the editor.', 'docxtowp' )
			: __( 'An SEO plugin such as Yoast SEO or Rank Math adds one.', 'docxtowp' );

		$checks = array();

		$n        = mb_strlen( $seo_title );
		$checks[] = self::check(
			'seo_title',
			__( 'SEO title length', 'docxtowp' ),
			$n >= self::TITLE_MIN && $n <= self::TITLE_MAX,
			/* translators: 1: characters, 2: minimum, 3: maximum */
			sprintf( __( '%1$d characters. Aim for %2$d–%3$d.', 'docxtowp' ), $n, self::TITLE_MIN, self::TITLE_MAX )
		);

		$n        = mb_strlen( $meta );
		$checks[] = self::check(
			'meta',
			__( 'Meta description length', 'docxtowp' ),
			$n >= self::META_MIN && $n <= self::META_MAX,
			0 === $n
				/* translators: %s: where to set it, a sentence */
				? sprintf( __( 'None yet. Write one of 120–160 characters. %s', 'docxtowp' ), $where )
				/* translators: 1: characters, 2: minimum, 3: maximum */
				: sprintf( __( '%1$d characters. Aim for %2$d–%3$d.', 'docxtowp' ), $n, self::META_MIN, self::META_MAX )
		);

		$words    = '' === $slug ? 0 : count( array_filter( explode( '-', $slug ), 'strlen' ) );
		$checks[] = self::check(
			'slug',
			__( 'Short URL slug', 'docxtowp' ),
			$words >= 1 && $words <= self::SLUG_WORDS && strlen( $slug ) <= self::SLUG_MAX,
			/* translators: 1: number of words, 2: maximum */
			sprintf( _n( '%1$d word. Aim for %2$d or fewer.', '%1$d words. Aim for %2$d or fewer.', $words, 'docxtowp' ), $words, self::SLUG_WORDS )
		);

		$no_kw    = sprintf(
			/* translators: %s: where to set it, a sentence */
			__( 'No focus keyphrase yet. %s', 'docxtowp' ),
			$where
		);
		$in_title = '' !== $kw && str_contains( self::norm( $seo_title ), $kw );
		$checks[] = self::check(
			'kw_title',
			__( 'Focus keyphrase in the SEO title', 'docxtowp' ),
			$in_title,
			'' === $kw
				? $no_kw
				: ( $in_title ? __( 'Found.', 'docxtowp' ) : __( 'Use the keyphrase, word for word, in the SEO title.', 'docxtowp' ) )
		);

		$first    = preg_match( '/<p\b[^>]*>(.*?)<\/p>/is', $content, $p ) ? self::text( $p[1] ) : '';
		$in_first = '' !== $kw && str_contains( self::norm( $first ), $kw );
		$in_meta  = '' !== $kw && str_contains( self::norm( $meta ), $kw );
		$checks[] = self::check(
			'kw_intro',
			__( 'Focus keyphrase in the introduction', 'docxtowp' ),
			$in_first || $in_meta,
			'' === $kw
				? $no_kw
				: ( $in_first
					? __( 'Found in the first paragraph.', 'docxtowp' )
					: ( $in_meta ? __( 'Found in the meta description.', 'docxtowp' ) : __( 'Use it in the first paragraph or the meta description.', 'docxtowp' ) ) )
		);

		$count    = self::word_count( $content );
		$checks[] = self::check(
			'length',
			/* translators: %d: minimum words */
			sprintf( __( '%d+ words', 'docxtowp' ), self::WORDS_MIN ),
			$count >= self::WORDS_MIN,
			/* translators: %d: words in the post */
			sprintf( _n( '%d word.', '%d words.', $count, 'docxtowp' ), $count )
		);

		preg_match_all( '/<h([1-6])\b/i', $content, $h );
		$levels  = array_map( 'intval', $h[1] );
		$skipped = false;
		$prev    = 1;
		foreach ( $levels as $level ) {
			if ( $level > $prev + 1 ) {
				$skipped = true;
			}
			$prev = $level;
		}
		$has_h2   = in_array( 2, $levels, true );
		$checks[] = self::check(
			'headings',
			__( 'Subheadings', 'docxtowp' ),
			$has_h2 && ! $skipped,
			! $has_h2
				? __( 'No Heading 2. Break the post into sections.', 'docxtowp' )
				: ( $skipped ? __( 'A heading level is skipped, such as H2 then H4.', 'docxtowp' ) : __( 'Sections with Heading 2.', 'docxtowp' ) )
		);

		preg_match_all( '/<img\b[^>]*>/i', $content, $imgs );
		$missing = 0;
		foreach ( $imgs[0] as $img ) {
			if ( ! preg_match( '/\salt=(["\'])\s*\S.*?\1/is', $img ) ) {
				++$missing;
			}
		}
		$total    = count( $imgs[0] );
		$checks[] = self::check(
			'alt',
			__( 'Image alt text', 'docxtowp' ),
			0 === $missing,
			0 === $total
				? __( 'No images in the post.', 'docxtowp' )
				: ( 0 === $missing
					/* translators: %d: images */
					? sprintf( _n( 'The image has alt text.', 'All %d images have alt text.', $total, 'docxtowp' ), $total )
					/* translators: 1: images without alt text, 2: images */
					: sprintf( __( '%1$d of %2$d images have no alt text.', 'docxtowp' ), $missing, $total ) )
		);

		$internal = self::internal_links( $content, $home );
		$checks[] = self::check(
			'internal_link',
			__( 'Internal link', 'docxtowp' ),
			$internal > 0,
			$internal > 0
				/* translators: %d: links */
				? sprintf( _n( '%d link to your own site.', '%d links to your own site.', $internal, 'docxtowp' ), $internal )
				: __( 'Link to at least one other page on your site.', 'docxtowp' )
		);

		$noindex  = ! empty( $in['noindex'] );
		$checks[] = self::check(
			'indexable',
			__( 'Search engines allowed', 'docxtowp' ),
			$public && ! $noindex,
			! $public
				? __( 'Settings → Reading asks search engines not to index this site.', 'docxtowp' )
				: ( $noindex ? __( 'This post is set to noindex in your SEO plugin.', 'docxtowp' ) : __( 'Google can index it once it is published.', 'docxtowp' ) )
		);

		$score = count( array_filter( $checks, static fn( array $c ): bool => $c['pass'] ) );

		return array(
			'score'  => $score,
			'total'  => count( $checks ),
			'checks' => $checks,
		);
	}

	/**
	 * The check for a saved post, reading its SEO fields from Yoast or Rank Math.
	 *
	 * @return array{score:int,total:int,checks:array<int, array{id:string,label:string,pass:bool,hint:string}>}
	 */
	public static function for_post( WP_Post $post ): array {
		$id   = (int) $post->ID;
		$meta = static fn( string $key ): string => (string) get_post_meta( $id, $key, true );

		$seo_title = $meta( '_yoast_wpseo_title' ) ?: $meta( 'rank_math_title' );
		// Yoast and Rank Math store variables such as %%sitename%%. The title as
		// a reader sees it is not knowable here, so a templated title counts as
		// the post title.
		if ( str_contains( $seo_title, '%' ) ) {
			$seo_title = '';
		}

		$robots  = $meta( 'rank_math_robots' );
		$noindex = '1' === $meta( '_yoast_wpseo_meta-robots-noindex' ) || str_contains( $robots, 'noindex' );

		return self::run(
			array(
				'title'           => get_the_title( $post ),
				'seo_title'       => $seo_title,
				'seo_description' => $meta( '_yoast_wpseo_metadesc' ) ?: $meta( 'rank_math_description' ),
				'keyphrase'       => $meta( '_yoast_wpseo_focuskw' ) ?: $meta( 'rank_math_focus_keyword' ),
				'slug'            => (string) $post->post_name,
				'content'         => (string) $post->post_content,
				'noindex'         => $noindex,
			)
		);
	}

	/**
	 * The card: a score ring and the checklist. Used on the success screen and
	 * the preview sidebar; the AJAX refresh sends the same markup.
	 *
	 * @param array{score:int,total:int,checks:array<int, array{id:string,label:string,pass:bool,hint:string}>} $result
	 * @param string $pro_url With a link, and the meta description or keyphrase
	 *                        check failed: one line saying Pro reads those from
	 *                        the document. Empty for no line.
	 * @param callable|null $footer Prints more at the foot of the card: the
	 *                              success screen's AI card, under the checks
	 *                              it offers to fix.
	 */
	public static function render( array $result, bool $animate = true, string $pro_url = '', ?callable $footer = null ): void {
		$score = (int) $result['score'];
		$total = max( 1, (int) $result['total'] );
		$tone  = $score >= 8 ? 'good' : ( $score >= 5 ? 'ok' : 'low' );

		$failed = array();
		foreach ( $result['checks'] as $check ) {
			if ( ! $check['pass'] ) {
				$failed[] = $check['id'];
			}
		}
		$seo_fields_failed = (bool) array_intersect( array( 'meta', 'kw_title', 'kw_intro' ), $failed );
		?>
		<div class="dtpost-check<?php echo $animate ? ' is-animated' : ''; ?>" data-tone="<?php echo esc_attr( $tone ); ?>">
			<div class="dtpost-check__head">
				<div class="dtpost-check__ring" style="--dtpost-score:<?php echo esc_attr( (string) round( 100 * $score / $total ) ); ?>" role="img" aria-label="<?php echo esc_attr( sprintf( /* translators: 1: checks passed, 2: checks */ __( '%1$d of %2$d checks passed', 'docxtowp' ), $score, $total ) ); ?>">
					<svg class="dtpost-check__svg" viewBox="0 0 104 104" aria-hidden="true" focusable="false">
						<circle class="dtpost-check__track" cx="52" cy="52" r="45"/>
						<?php if ( $score > 0 ) : ?>
						<circle class="dtpost-check__bar" cx="52" cy="52" r="45" pathLength="100" transform="rotate(-90 52 52)"/>
						<?php endif; ?>
					</svg>
					<span class="dtpost-check__num" data-count="<?php echo esc_attr( (string) $score ); ?>"><?php echo esc_html( (string) $score ); ?></span><span class="dtpost-check__of">/<?php echo esc_html( (string) $total ); ?></span>
				</div>
				<p class="dtpost-check__title"><?php esc_html_e( 'Import SEO check', 'docxtowp' ); ?></p>
				<p class="dtpost-check__sub"><?php esc_html_e( 'SEO basics you can fix before publishing. Not a ranking: Yoast SEO or Rank Math has the full analysis in the editor.', 'docxtowp' ); ?></p>
			</div>
			<ul class="dtpost-check__list">
				<?php foreach ( $result['checks'] as $i => $check ) : ?>
				<li class="<?php echo $check['pass'] ? 'is-pass' : 'is-fail'; ?>" style="--dtpost-i:<?php echo (int) $i; ?>">
					<span class="dtpost-check__mark" aria-hidden="true"><?php echo $check['pass'] ? '✓' : '✕'; ?></span>
					<span><strong><?php echo esc_html( $check['label'] ); ?></strong> <span class="dtpost-check__hint"><?php echo esc_html( $check['hint'] ); ?></span></span>
				</li>
				<?php endforeach; ?>
			</ul>
			<?php if ( '' !== $pro_url && $seo_fields_failed ) : ?>
			<p class="dtpost-check__note">
				<span class="dtpost-pro-card__badge"><?php esc_html_e( 'Pro', 'docxtowp' ); ?></span>
				<?php esc_html_e( 'DocxToWP Pro reads the SEO title, meta description and focus keyphrase from the document into Yoast SEO or Rank Math.', 'docxtowp' ); ?>
				<a href="<?php echo esc_url( $pro_url ); ?>" target="_blank" rel="noopener"><?php esc_html_e( 'See how', 'docxtowp' ); ?></a>
			</p>
			<?php endif; ?>
			<?php
			if ( $footer ) {
				$footer();
			}
			?>
		</div>
		<?php
	}

	/** @return array{id:string,label:string,pass:bool,hint:string} */
	private static function check( string $id, string $label, bool $pass, string $hint ): array {
		return array(
			'id'    => $id,
			'label' => $label,
			'pass'  => $pass,
			'hint'  => $hint,
		);
	}

	private static function text( string $html ): string {
		return trim( (string) preg_replace( '/[\s\x{A0}]+/u', ' ', html_entity_decode( wp_strip_all_tags( $html ), ENT_QUOTES, 'UTF-8' ) ) );
	}

	/** Lower case, single spaces, curly quotes straightened, for matching a keyphrase. */
	private static function norm( string $text ): string {
		$text = str_replace( array( '’', '‘', '“', '”' ), array( "'", "'", '"', '"' ), $text );
		return mb_strtolower( trim( (string) preg_replace( '/[\s\x{A0}]+/u', ' ', $text ) ) );
	}

	private static function word_count( string $html ): int {
		// Block comments and footnote markup are not words a reader sees.
		$html = (string) preg_replace( '/<!--.*?-->/s', ' ', $html );
		$html = (string) preg_replace( '/<\/(p|li|h[1-6]|td|th|blockquote|div)>/i', ' ', $html );
		return (int) preg_match_all( '/[\p{L}\p{N}][\p{L}\p{N}\'’\-]*/u', self::text( $html ) );
	}

	/** Links to this site: relative ones, and absolute ones on the same host. */
	private static function internal_links( string $html, string $home ): int {
		$host = strtolower( (string) wp_parse_url( $home, PHP_URL_HOST ) );
		$host = preg_replace( '/^www\./', '', $host );
		preg_match_all( '/<a\b[^>]*\shref=(["\'])(.*?)\1/is', $html, $m );

		$count = 0;
		foreach ( $m[2] as $href ) {
			$href = trim( html_entity_decode( $href, ENT_QUOTES, 'UTF-8' ) );
			if ( '' === $href || str_starts_with( $href, '#' ) || preg_match( '/^(?:mailto|tel|javascript):/i', $href ) ) {
				continue;
			}
			if ( preg_match( '#^(?:[a-z][a-z0-9+.\-]*:)?//#i', $href ) ) {
				$link = preg_replace( '/^www\./', '', strtolower( (string) wp_parse_url( $href, PHP_URL_HOST ) ) );
				if ( '' !== $host && $link === $host ) {
					++$count;
				}
				continue;
			}
			++$count;
		}
		return $count;
	}
}
