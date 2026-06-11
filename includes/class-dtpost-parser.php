<?php
/**
 * Parses .docx files into clean HTML for DocxToPost.
 *
 * Handles: headings, paragraphs, bold/italic/underline, lists, tables,
 * hyperlinks, and — critically — inline images (<w:drawing>/<w:pict>).
 *
 * Image pipeline (ZipArchive path):
 *   1. parse_run()  detects <w:drawing> and emits  <img data-docx-img="image1.jpg" alt="">
 *   2. reattach_images() opens the zip, uploads each word/media/* file to WP Media,
 *      then replaces data-docx-img="..." src attributes with real WP URLs.
 *
 * Mammoth path: Mammoth emits <img src="data:…base64…"> which reattach_images() handles.
 *
 * @package DocxToPost
 */

defined( 'ABSPATH' ) || exit;

class DTPost_Parser {

	const W_NS   = 'http://schemas.openxmlformats.org/wordprocessingml/2006/main';
	const R_NS   = 'http://schemas.openxmlformats.org/officeDocument/2006/relationships';
	const DRAW_NS= 'http://schemas.openxmlformats.org/drawingml/2006/wordprocessingDrawing';
	const PIC_NS = 'http://schemas.openxmlformats.org/drawingml/2006/picture';
	const BLIP_NS= 'http://schemas.openxmlformats.org/drawingml/2006/main';
	const RELSNS = 'http://schemas.openxmlformats.org/package/2006/relationships';

	/** rId → filename map built from word/_rels/document.xml.rels */
	private array $image_rids = [];

	// =========================================================================
	// Public entry point
	// =========================================================================

	/**
	 * @return array{title:string,content:string}|WP_Error
	 */
	public function parse( string $file_path, string $original_name = '' ): array|WP_Error {
		if ( ! file_exists( $file_path ) ) {
			return new WP_Error( 'dtpost_missing_file', __( 'Document file not found.', 'docxtowp' ) );
		}

		if ( class_exists( '\Mammoth\Mammoth' ) ) {
			return $this->parse_with_mammoth( $file_path, $original_name );
		}

		return $this->parse_with_ziparchive( $file_path, $original_name );
	}

	// =========================================================================
	// Mammoth path
	// =========================================================================

	private function parse_with_mammoth( string $file_path, string $original_name ): array|WP_Error {
		try {
			$mammoth = new \Mammoth\Mammoth();
			$result  = $mammoth->convertToHtml( $file_path );
			$html    = $result->getValue();

			if ( empty( trim( $html ) ) ) {
				return new WP_Error( 'dtpost_empty', __( 'Document appears to be empty.', 'docxtowp' ) );
			}

			$html    = $this->clean_html( $html );
			$title   = $this->extract_title( $html, $file_path, $original_name );
			$content = $this->remove_first_h1( $html );

			// Process and upload any base64-encoded images from Mammoth output.
			$content = $this->reattach_images( $content, $file_path );

			return compact( 'title', 'content' );
		} catch ( \Throwable $e ) {
			return new WP_Error( 'dtpost_mammoth', $e->getMessage() );
		}
	}

	// =========================================================================
	// ZipArchive path
	// =========================================================================

	private function parse_with_ziparchive( string $file_path, string $original_name ): array|WP_Error {
		if ( ! class_exists( 'ZipArchive' ) ) {
			return new WP_Error( 'dtpost_no_zip', __( 'ZipArchive PHP extension is not available.', 'docxtowp' ) );
		}

		$zip = new ZipArchive();
		if ( true !== $zip->open( $file_path ) ) {
			return new WP_Error( 'dtpost_corrupt', __( 'Could not open document. File may be corrupted.', 'docxtowp' ) );
		}

		$document_xml = $zip->getFromName( 'word/document.xml' );
		$doc_rels_xml = $zip->getFromName( 'word/_rels/document.xml.rels' );
		$zip->close();

		if ( false === $document_xml ) {
			return new WP_Error( 'dtpost_invalid_docx', __( 'Invalid .docx file structure.', 'docxtowp' ) );
		}

		// Build maps from rels file.
		$link_map         = $this->build_link_map( $doc_rels_xml ?: '' );
		$this->image_rids = $this->build_image_rid_map( $doc_rels_xml ?: '' );

		$html = $this->xml_to_html( $document_xml, $link_map );

		if ( empty( trim( $html ) ) ) {
			return new WP_Error( 'dtpost_empty', __( 'Document appears to be empty or could not be parsed.', 'docxtowp' ) );
		}

		$html    = $this->clean_html( $html );
		$title   = $this->extract_title( $html, $file_path, $original_name );
		$content = $this->remove_first_h1( $html );

		// Upload all embedded images from the DOCX to the WP Media Library.
		$content = $this->reattach_images( $content, $file_path );

		return compact( 'title', 'content' );
	}

	// =========================================================================
	// XML → HTML
	// =========================================================================

	private function xml_to_html( string $xml_str, array $link_map ): string {
		libxml_use_internal_errors( true );
		$dom = new DOMDocument();
		if ( ! $dom->loadXML( $xml_str ) ) {
			$dom->recover = true;
			$dom->loadXML( $xml_str, LIBXML_NOERROR | LIBXML_NOWARNING | LIBXML_RECOVER );
		}
		libxml_clear_errors();

		$body_list = $dom->getElementsByTagNameNS( self::W_NS, 'body' );
		if ( 0 === $body_list->length ) { return ''; }

		$body      = $body_list->item( 0 );
		$html      = '';
		$list_open = false;
		$list_tag  = 'ul';

		foreach ( $body->childNodes as $node ) {
			if ( XML_ELEMENT_NODE !== $node->nodeType ) { continue; }
			$local = $node->localName;

			if ( 'p' === $local ) {
				[ $tag, $inner ] = $this->parse_paragraph( $node, $link_map );

				if ( 'li' === $tag ) {
					if ( ! $list_open ) {
						$list_tag  = $this->detect_list_type( $node );
						$html     .= '<' . $list_tag . '>' . "\n";
						$list_open = true;
					}
					$html .= '<li>' . $inner . '</li>' . "\n";
				} else {
					if ( $list_open ) {
						$html     .= '</' . $list_tag . '>' . "\n";
						$list_open = false;
					}
					// Images produce non-text inner — allow empty text inner for img-only paragraphs.
					if ( $tag && ( '' !== trim( wp_strip_all_tags( $inner ) ) || '' !== trim( $inner ) ) ) {
						$html .= '<' . $tag . '>' . $inner . '</' . $tag . '>' . "\n";
					}
				}

			} elseif ( 'tbl' === $local ) {
				if ( $list_open ) {
					$html     .= '</' . $list_tag . '>' . "\n";
					$list_open = false;
				}
				$html .= $this->parse_table( $node, $link_map );
			}
		}

		if ( $list_open ) { $html .= '</' . $list_tag . '>' . "\n"; }
		return $html;
	}

	// ── Paragraph ──────────────────────────────────────────────────────────────

	/** @return array{0:string,1:string} */
	private function parse_paragraph( DOMElement $p, array $link_map ): array {
		$style = $this->get_paragraph_style( $p );
		$inner = $this->get_paragraph_inner( $p, $link_map );

		// If inner contains an <img> (image-only paragraph) keep it even without text.
		$has_img  = str_contains( $inner, '<img' );
		$has_text = '' !== trim( wp_strip_all_tags( $inner ) );

		if ( ! $has_img && ! $has_text ) {
			return [ '', '' ];
		}

		if ( preg_match( '/^heading[\s_\-]?1$/i', $style ) ) { return [ 'h1', $inner ]; }
		if ( preg_match( '/^heading[\s_\-]?2$/i', $style ) ) { return [ 'h2', $inner ]; }
		if ( preg_match( '/^heading[\s_\-]?3$/i', $style ) ) { return [ 'h3', $inner ]; }
		if ( preg_match( '/^heading[\s_\-]?4$/i', $style ) ) { return [ 'h4', $inner ]; }
		if ( preg_match( '/^heading[\s_\-]?5$/i', $style ) ) { return [ 'h5', $inner ]; }
		if ( preg_match( '/^heading[\s_\-]?6$/i', $style ) ) { return [ 'h6', $inner ]; }

		if ( preg_match( '/^(list|listparagraph|listbullet|listnumber|listcontinue)/i', $style ) ) {
			return [ 'li', $inner ];
		}

		$pPr = $p->getElementsByTagNameNS( self::W_NS, 'pPr' );
		if ( $pPr->length > 0 && $pPr->item(0)->getElementsByTagNameNS( self::W_NS, 'numPr' )->length > 0 ) {
			return [ 'li', $inner ];
		}

		// Image-only paragraph — wrap in <p> so it renders properly.
		return [ 'p', $inner ];
	}

	// ── Paragraph inner (runs + drawings) ─────────────────────────────────────

	private function get_paragraph_inner( DOMElement $p, array $link_map ): string {
		$html = '';
		foreach ( $p->childNodes as $child ) {
			if ( XML_ELEMENT_NODE !== $child->nodeType ) { continue; }
			$local = $child->localName;

			if ( 'r' === $local ) {
				$html .= $this->parse_run( $child );
			} elseif ( 'hyperlink' === $local ) {
				$rId  = $child->getAttributeNS( self::R_NS, 'id' );
				if ( '' === $rId ) { $rId = $child->getAttribute( 'r:id' ); }
				$url  = $link_map[ $rId ] ?? '#';
				$text = '';
				foreach ( $child->childNodes as $run ) {
					if ( XML_ELEMENT_NODE === $run->nodeType && 'r' === $run->localName ) {
						$text .= $this->parse_run( $run );
					}
				}
				$html .= '<a href="' . esc_url( $url ) . '">' . $text . '</a>';
			} elseif ( 'ins' === $local ) {
				foreach ( $child->childNodes as $run ) {
					if ( XML_ELEMENT_NODE === $run->nodeType && 'r' === $run->localName ) {
						$html .= $this->parse_run( $run );
					}
				}
			}
			// 'del' silently skipped.
		}
		return $html;
	}

	// ── Run (text + inline images) ─────────────────────────────────────────────

	private function parse_run( DOMElement $r ): string {
		$text   = '';
		$bold   = false;
		$italic = false;
		$under  = false;
		$img_html = '';

		foreach ( $r->childNodes as $child ) {
			if ( XML_ELEMENT_NODE !== $child->nodeType ) { continue; }
			$local = $child->localName;

			if ( 'rPr' === $local ) {
				$b = $child->getElementsByTagNameNS( self::W_NS, 'b' );
				if ( $b->length > 0 ) {
					$v    = $b->item(0)->getAttributeNS( self::W_NS, 'val' );
					$bold = ( '' === $v || 'true' === $v || '1' === $v );
				}
				$i = $child->getElementsByTagNameNS( self::W_NS, 'i' );
				if ( $i->length > 0 ) {
					$v      = $i->item(0)->getAttributeNS( self::W_NS, 'val' );
					$italic = ( '' === $v || 'true' === $v || '1' === $v );
				}
				$u = $child->getElementsByTagNameNS( self::W_NS, 'u' );
				if ( $u->length > 0 ) {
					$uv    = $u->item(0)->getAttributeNS( self::W_NS, 'val' );
					if ( '' === $uv ) { $uv = $u->item(0)->getAttribute( 'w:val' ); }
					$under = ( '' !== $uv && 'none' !== $uv );
				}
			} elseif ( 't' === $local ) {
				$text .= esc_html( $child->nodeValue );
			} elseif ( 'br' === $local ) {
				$text .= '<br>';
			} elseif ( 'tab' === $local ) {
				$text .= '&nbsp;&nbsp;&nbsp;&nbsp;';
			} elseif ( 'drawing' === $local ) {
				// ── INLINE IMAGE (modern docx) ────────────────────────────────
				$img_html .= $this->parse_drawing( $child );
			} elseif ( 'pict' === $local ) {
				// ── INLINE IMAGE (legacy VML) ─────────────────────────────────
				$img_html .= $this->parse_pict( $child );
			}
		}

		// Apply formatting to text.
		if ( '' !== $text ) {
			if ( $under  ) { $text = '<u>' . $text . '</u>'; }
			if ( $italic ) { $text = '<em>' . $text . '</em>'; }
			if ( $bold   ) { $text = '<strong>' . $text . '</strong>'; }
		}

		return $text . $img_html;
	}

	// ── Drawing (modern <w:drawing> / DrawingML) ───────────────────────────────

	/**
	 * Extracts the rId from a <w:drawing> element and emits a placeholder <img>.
	 * The placeholder uses data-docx-img="filename" which reattach_images() replaces.
	 */
	private function parse_drawing( DOMElement $drawing ): string {
		// <wp:inline> or <wp:anchor> → <a:graphic> → <a:graphicData> → <pic:pic> → <pic:blipFill> → <a:blip r:embed="rIdX">
		$blips = $drawing->getElementsByTagNameNS( self::BLIP_NS, 'blip' );
		if ( 0 === $blips->length ) {
			return '';
		}

		$blip = $blips->item( 0 );
		$rId  = $blip->getAttributeNS( self::R_NS, 'embed' );
		if ( '' === $rId ) {
			$rId = $blip->getAttribute( 'r:embed' );
		}

		if ( '' === $rId || ! isset( $this->image_rids[ $rId ] ) ) {
			return '';
		}

		$filename = $this->image_rids[ $rId ];

		// Try to get description from <wp:docPr descr="..."> for alt text.
		$ns_wp    = 'http://schemas.openxmlformats.org/drawingml/2006/wordprocessingDrawing';
		$docPrs   = $drawing->getElementsByTagNameNS( $ns_wp, 'docPr' );
		$alt      = '';
		if ( $docPrs->length > 0 ) {
			$alt = $docPrs->item(0)->getAttribute( 'descr' );
		}

		return '<img data-docx-img="' . esc_attr( $filename ) . '" alt="' . esc_attr( $alt ) . '" style="max-width:100%;height:auto">';
	}

	// ── Pict (legacy VML) ──────────────────────────────────────────────────────

	private function parse_pict( DOMElement $pict ): string {
		// <v:shape> → <v:imagedata r:id="rIdX">
		$ns_v = 'urn:schemas-microsoft-com:vml';
		$imgs = $pict->getElementsByTagNameNS( $ns_v, 'imagedata' );
		if ( 0 === $imgs->length ) {
			return '';
		}

		$imgdata = $imgs->item( 0 );
		$rId     = $imgdata->getAttributeNS( self::R_NS, 'id' );
		if ( '' === $rId ) { $rId = $imgdata->getAttribute( 'r:id' ); }

		if ( '' === $rId || ! isset( $this->image_rids[ $rId ] ) ) {
			return '';
		}

		$filename = $this->image_rids[ $rId ];
		return '<img data-docx-img="' . esc_attr( $filename ) . '" alt="" style="max-width:100%;height:auto">';
	}

	// ── Table ──────────────────────────────────────────────────────────────────

	private function parse_table( DOMElement $tbl, array $link_map ): string {
		$html = '<table style="border-collapse:collapse;width:100%">' . "\n";
		$rows = $tbl->getElementsByTagNameNS( self::W_NS, 'tr' );
		foreach ( $rows as $row ) {
			$html  .= '<tr>';
			$cells  = $row->getElementsByTagNameNS( self::W_NS, 'tc' );
			foreach ( $cells as $cell ) {
				$cell_html = '';
				$paras     = $cell->getElementsByTagNameNS( self::W_NS, 'p' );
				foreach ( $paras as $cp ) {
					$inner = $this->get_paragraph_inner( $cp, $link_map );
					if ( '' !== trim( $inner ) ) { $cell_html .= $inner . ' '; }
				}
				$html .= '<td style="border:1px solid #dcdcde;padding:6px 8px">' . trim( $cell_html ) . '</td>';
			}
			$html .= '</tr>' . "\n";
		}
		$html .= '</table>' . "\n";
		return $html;
	}

	// =========================================================================
	// Image pipeline: upload to WP Media + replace placeholders
	// =========================================================================

	/**
	 * Main image processing function — called after HTML generation.
	 *
	 * Steps:
	 *   A. Find all  data-docx-img="filename"  placeholders emitted by parse_drawing/parse_pict.
	 *   B. Open the zip, find matching word/media/{filename} entries, upload each to WP Media.
	 *   C. Replace placeholder with real <img src="https://..."> tag.
	 *   D. Also handle any base64 src="data:..." images (Mammoth output).
	 */
	private function reattach_images( string $html, string $file_path ): string {
		// DTPost_Image::load_wp_upload_functions() loads any required WP admin helpers.
		$image_handler = new DTPost_Image();

		// ── A. Collect all placeholder filenames from the HTML ──────────────
		$placeholders = [];
		if ( preg_match_all( '/data-docx-img="([^"]+)"/i', $html, $matches ) ) {
			$placeholders = array_unique( $matches[1] );
		}

		// ── B & C. Open zip, upload, replace ────────────────────────────────
		if ( ! empty( $placeholders ) && class_exists( 'ZipArchive' ) ) {
			$zip = new ZipArchive();
			if ( true === $zip->open( $file_path ) ) {
				foreach ( $placeholders as $filename ) {
					// The blob is at word/media/{filename} inside the zip.
					$blob = $zip->getFromName( 'word/media/' . $filename );
					if ( false === $blob ) {
						// Try case-insensitive search through all entries.
						for ( $i = 0; $i < $zip->numFiles; $i++ ) {
							$entry = $zip->getNameIndex( $i );
							if ( strtolower( $entry ) === strtolower( 'word/media/' . $filename ) ) {
								$blob = $zip->getFromIndex( $i );
								break;
							}
						}
					}

					if ( false === $blob || '' === $blob ) {
						continue;
					}

					$attach_id = $image_handler->upload_blob_to_media( $blob, $filename );
					if ( ! $attach_id ) {
						continue;
					}

					$url = wp_get_attachment_url( $attach_id );
					if ( ! $url ) {
						continue;
					}

					// Replace the placeholder attribute with a real src URL.
					// The <img> tag already has all other attributes set by parse_drawing.
					$html = preg_replace(
						'/data-docx-img="' . preg_quote( $filename, '/' ) . '"/i',
						'src="' . esc_url( $url ) . '"',
						$html
					);
				}
				$zip->close();
			}
		}

		// Remove any leftover data-docx-img placeholders that couldn't be resolved.
		$html = preg_replace( '/<img[^>]+data-docx-img="[^"]*"[^>]*>/i', '', $html );

		// ── D. Base64 images (Mammoth output) ────────────────────────────────
		$html = preg_replace_callback(
			'/<img[^>]+src="data:([^;]+);base64,([^"]+)"([^>]*)>/i',
			function ( array $m ) use ( $image_handler ): string {
				$mime      = $m[1];
				$ext       = explode( '/', $mime )[1] ?? 'jpg';
				$ext       = preg_replace( '/[^a-z0-9]/', '', strtolower( $ext ) );
				$blob      = base64_decode( $m[2] );
				$attach_id = $image_handler->upload_blob_to_media(
					$blob,
					'docx-img-' . wp_generate_password( 8, false ) . '.' . $ext
				);
				if ( ! $attach_id ) {
					return '';
				}
				$url = wp_get_attachment_url( $attach_id );
				return '<img src="' . esc_url( $url ) . '" alt="" style="max-width:100%;height:auto">';
			},
			$html
		);

		return $html;
	}

	// =========================================================================
	// Relationship maps
	// =========================================================================

	/**
	 * Build rId → URL map for hyperlinks.
	 * @return array<string,string>
	 */
	private function build_link_map( string $rels_xml ): array {
		$map = [];
		if ( empty( $rels_xml ) ) { return $map; }
		libxml_use_internal_errors( true );
		$dom = new DOMDocument();
		$dom->loadXML( $rels_xml );
		libxml_clear_errors();
		foreach ( $dom->getElementsByTagName( 'Relationship' ) as $rel ) {
			if ( str_contains( (string) $rel->getAttribute( 'Type' ), 'hyperlink' ) ) {
				$map[ $rel->getAttribute( 'Id' ) ] = $rel->getAttribute( 'Target' );
			}
		}
		return $map;
	}

	/**
	 * Build rId → filename map for images.
	 * Parses word/_rels/document.xml.rels and finds entries whose Target is media/*.
	 *
	 * @return array<string,string>  rId => bare filename (e.g. "image1.jpeg")
	 */
	private function build_image_rid_map( string $rels_xml ): array {
		$map = [];
		if ( empty( $rels_xml ) ) { return $map; }
		libxml_use_internal_errors( true );
		$dom = new DOMDocument();
		$dom->loadXML( $rels_xml );
		libxml_clear_errors();
		foreach ( $dom->getElementsByTagName( 'Relationship' ) as $rel ) {
			$type   = (string) $rel->getAttribute( 'Type' );
			$target = (string) $rel->getAttribute( 'Target' );
			$id     = (string) $rel->getAttribute( 'Id' );

			// image relationships look like: .../image or .../hdphoto
			if ( preg_match( '#/image$|/hdphoto$#i', $type ) ) {
				// Target is typically "media/image1.jpeg" (relative to word/)
				$filename = basename( $target );
				$map[ $id ] = $filename;
			}
		}
		return $map;
	}

	// =========================================================================
	// Helpers
	// =========================================================================

	private function get_paragraph_style( DOMElement $p ): string {
		$pPr = $p->getElementsByTagNameNS( self::W_NS, 'pPr' );
		if ( 0 === $pPr->length ) { return ''; }
		$pStyle = $pPr->item(0)->getElementsByTagNameNS( self::W_NS, 'pStyle' );
		if ( 0 === $pStyle->length ) { return ''; }
		$val = $pStyle->item(0)->getAttributeNS( self::W_NS, 'val' );
		if ( '' === $val ) { $val = $pStyle->item(0)->getAttribute( 'w:val' ); }
		return (string) $val;
	}

	private function detect_list_type( DOMElement $p ): string {
		return preg_match( '/number|num|ordered/i', $this->get_paragraph_style( $p ) ) ? 'ol' : 'ul';
	}

	private function clean_html( string $html ): string {
		$html = preg_replace( '/<\/?[a-z]+:[^>]*>/i', '', $html );
		$html = preg_replace( '/\s+(style|class|lang|dir|xml:lang)="[^"]*"/i', '', $html );
		// Don't collapse whitespace — it can eat spaces between inline elements.
		$html = preg_replace( '/<(p|li|h[1-6])>\s*<\/\1>/i', '', $html );
		return trim( $html );
	}

	private function extract_title( string $html, string $file_path, string $original_name ): string {
		foreach ( [ 'h1', 'h2' ] as $tag ) {
			if ( preg_match( '/<' . $tag . '[^>]*>(.*?)<\/' . $tag . '>/is', $html, $m ) ) {
				$t = trim( wp_strip_all_tags( $m[1] ) );
				if ( '' !== $t ) { return $t; }
			}
		}
		if ( '' !== $original_name ) {
			$base = pathinfo( $original_name, PATHINFO_FILENAME );
			if ( '' !== $base ) {
				return ucwords( str_replace( [ '-', '_', '.' ], ' ', $base ) );
			}
		}
		$basename = pathinfo( $file_path, PATHINFO_FILENAME );
		if ( preg_match( '/^[0-9a-f\-]{32,36}$/i', $basename ) ) {
			return __( 'Untitled Document', 'docxtowp' );
		}
		return ucwords( str_replace( [ '-', '_', '.' ], ' ', $basename ) );
	}

	private function remove_first_h1( string $html ): string {
		return preg_replace( '/<h1[^>]*>.*?<\/h1>\s*/is', '', $html, 1 );
	}
}

