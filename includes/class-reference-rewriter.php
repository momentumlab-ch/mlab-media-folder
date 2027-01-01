<?php
/**
 * Points stored references from one file to another.
 *
 * @package MomentumLab\MediaFolder
 */

namespace MomentumLab\MediaFolder;

defined( 'ABSPATH' ) || exit;

/**
 * Changes a stored value only where the meaning is certain, and then lets
 * Usage_Parser prove the result: the copy is gone and every other reference
 * is still there. Everything else is refused, so nothing is half changed.
 *
 * Works on plain values without a database.
 */
final class Reference_Rewriter {

	/**
	 * Blocks whose attribute "id" is the ID of a file.
	 */
	const MEDIA_BLOCKS = array( 'image', 'cover', 'video', 'audio', 'file' );

	/**
	 * Keys that certainly hold the ID of a file.
	 */
	const SURE_KEYS = '/^(?:[\w-]*(?:image|media|attachment|thumbnail|logo|photo|picture)[_-]?id|custom_logo|site_logo|site_icon|[\w-]*(?:gallery|image|media|attachment)[_-]?ids|gallery|images)$/i';

	/**
	 * Keys that hold the ID of a file if its address is next to them. Alone
	 * they can be the number of a profile or of a video on another website.
	 */
	const LIKELY_KEYS = '/^(?:id|(?:[\w-]*[_-])?(?:file|video|audio|icon|poster|cover|background)[_-]?id)$/i';

	/**
	 * Set when a part of the value cannot be written back safely.
	 *
	 * @var bool
	 */
	private $unsafe = false;

	/**
	 * Hosts of this website, with port.
	 *
	 * @var string[]
	 */
	private $hosts;

	/**
	 * ID of the copy.
	 *
	 * @var int
	 */
	private $from;

	/**
	 * ID of the file that stays.
	 *
	 * @var int
	 */
	private $to;

	/**
	 * Path of a file of the copy => path of the same file of the original.
	 *
	 * @var array<string,string>
	 */
	private $paths;

	/**
	 * Path of the uploads folder in URLs.
	 *
	 * @var string
	 */
	private $upload_path;

	/**
	 * Sets what is replaced.
	 *
	 * @param int                  $from        ID of the copy.
	 * @param int                  $to          ID of the original.
	 * @param array<string,string> $paths       Paths relative to the uploads folder.
	 * @param string               $upload_path Path of the uploads folder in URLs.
	 * @param string[]             $hosts       Hosts of this website.
	 */
	public function __construct( int $from, int $to, array $paths, string $upload_path, array $hosts ) {
		$this->hosts       = $hosts;
		$this->from        = $from;
		$this->to          = $to;
		$this->paths       = $paths;
		$this->upload_path = trim( $upload_path, '/' );
	}

	/**
	 * Whether a stored value refers to the copy.
	 *
	 * @param mixed $value Stored value.
	 * @param bool  $plain Whether the value holds nothing but IDs.
	 */
	public function concerns( $value, bool $plain ): bool {
		$found = $this->references( $value, $plain );
		return in_array( $this->from, $found['ids'], true ) || array_filter( $found['paths'], array( $this, 'is_copy' ) );
	}

	/**
	 * The value with all references to the copy changed.
	 *
	 * @param string $value Stored value.
	 * @param bool   $plain Whether the value holds nothing but IDs.
	 * @return string|null Null if the change is not certain.
	 */
	public function rewrite( string $value, bool $plain ): ?string {
		$this->unsafe = false;
		$result       = $this->convert( $value, $plain );
		return null !== $result && ! $this->unsafe && $this->proven( $value, $result, $plain ) ? $result : null;
	}

	/**
	 * IDs and paths in a value.
	 *
	 * @param mixed $value Stored value.
	 * @param bool  $plain Whether the value holds nothing but IDs.
	 * @return array{ids:int[], paths:string[]}
	 */
	private function references( $value, bool $plain ): array {
		$found = Usage_Parser::references( $value, $this->upload_path );
		if ( $plain ) {
			preg_match_all( '/\d+/', (string) preg_replace( '/\b[sai]:\d+:(?=["{])/', '', Usage_Parser::text( $value ) ), $numbers );
			$found['ids'] = array_merge( $found['ids'], array_map( 'intval', $numbers[0] ) );
		}
		return $found;
	}

	/**
	 * Whether a path belongs to the copy, including sizes nobody knows.
	 *
	 * @param string $path Path.
	 */
	private function is_copy( string $path ): bool {
		return isset( $this->paths[ $path ] ) || array_intersect( Usage_Parser::main_files( $path ), array_map( 'strval', array_keys( $this->paths ) ) );
	}

	/**
	 * Compares the references before and after the change.
	 *
	 * @param string $before Value before.
	 * @param string $after  Value after.
	 * @param bool   $plain  Whether the value holds nothing but IDs.
	 */
	private function proven( string $before, string $after, bool $plain ): bool {
		if ( $this->concerns( $after, $plain ) ) {
			return false;
		}
		$old = $this->references( $before, $plain );
		$new = $this->references( $after, $plain );
		$ids = array_map( fn( int $id ): int => $id === $this->from ? $this->to : $id, $old['ids'] );
		$to  = array_map( fn( string $path ): string => $this->paths[ $path ] ?? $path, $old['paths'] );
		return self::same( $ids, $new['ids'] ) && self::same( $to, $new['paths'] );
	}

	/**
	 * Whether two lists hold the same values in any order.
	 *
	 * @param array $one First list.
	 * @param array $two Second list.
	 */
	private static function same( array $one, array $two ): bool {
		return ! array_diff( $one, $two ) && ! array_diff( $two, $one );
	}

	/**
	 * Changes serialized values, JSON or text.
	 *
	 * @param string $value Stored value.
	 * @param bool   $plain Whether the value holds nothing but IDs.
	 */
	private function convert( string $value, bool $plain ): ?string {
		if ( preg_match( '/^(?:a|O|s|C|E):\d+:/', $value ) ) {
			// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.PHP.DiscouragedPHPFunctions.serialize_unserialize -- Objects are never created.
			$data = @unserialize( $value, array( 'allowed_classes' => false ) );
			// Objects and damaged values cannot be written back safely.
			// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.serialize_serialize -- Same format as stored.
			if ( false === $data || serialize( $data ) !== $value || preg_match( '/(?:^|[;{}])[OCE]:\d+:"/', $value ) ) {
				return null;
			}
			// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.serialize_serialize -- Same format as stored.
			return serialize( $plain ? $this->plain( $data ) : $this->walk( $data ) );
		}
		if ( $plain ) {
			return (string) $this->plain( $value );
		}
		if ( preg_match( '/^\s*[\[{]/', $value ) ) {
			$data = json_decode( $value );
			if ( is_array( $data ) || is_object( $data ) ) {
				return self::keeps_numbers( $value, $data ) ? self::json( $this->walk( $data ) ) : null;
			}
		}
		return $this->text( $value );
	}

	/**
	 * Encodes like WordPress and the page builders do.
	 *
	 * @param mixed $data Data.
	 */
	private static function json( $data ): ?string {
		// phpcs:ignore WordPress.WP.AlternativeFunctions.json_encode_json_encode -- Works without WordPress in the tests.
		$json = json_encode( $data, JSON_PRESERVE_ZERO_FRACTION );
		return false === $json ? null : $json;
	}

	/**
	 * Whether JSON stays the same when it is read and written. Very large or
	 * very exact numbers would change.
	 *
	 * @param string $json JSON.
	 * @param mixed  $data Its content.
	 */
	private static function keeps_numbers( string $json, $data ): bool {
		$shape = static fn( string $text ): ?string => preg_replace( array( '/"[^"\\\\]*+(?:\\\\.[^"\\\\]*+)*+"/s', '/\s+/' ), array( '""', '' ), $text );
		$again = self::json( $data );
		$old   = $shape( $json );
		return null !== $again && null !== $old && $shape( $again ) === $old;
	}

	/**
	 * A value that is an ID, a list of IDs or an array of them.
	 *
	 * @param mixed $value Value.
	 * @return mixed
	 */
	private function plain( $value ) {
		if ( is_array( $value ) ) {
			return array_map( array( $this, 'plain' ), $value );
		}
		if ( is_int( $value ) ) {
			return $value === $this->from ? $this->to : $value;
		}
		if ( is_string( $value ) ) {
			return preg_match( '/^[\d\s,]+$/', $value ) ? $this->numbers( $value ) : $this->text( $value );
		}
		return $value;
	}

	/**
	 * Replaces the ID in a list like "3,12,7".
	 *
	 * @param string $numbers List.
	 */
	private function numbers( string $numbers ): string {
		return (string) preg_replace( '/(?<!\d)' . $this->from . '(?!\d)/', (string) $this->to, $numbers );
	}

	/**
	 * Arrays and objects from JSON or PHP.
	 *
	 * @param mixed  $data  Data.
	 * @param string $block Name of the block the attributes belong to.
	 * @return mixed
	 */
	private function walk( $data, string $block = '' ) {
		if ( is_string( $data ) ) {
			return $this->nested( $data );
		}
		if ( ! is_array( $data ) && ! is_object( $data ) ) {
			return $data;
		}
		$rows  = (array) $data;
		$media = in_array( $block, self::MEDIA_BLOCKS, true ) || $this->has_address( $rows );
		foreach ( $rows as $key => $value ) {
			$list = 'ids' === $key && in_array( $block, array( 'gallery', 'playlist' ), true );
			$new  = $list || $this->is_reference( (string) $key, $value, $rows, $media ) ? $this->plain( $value ) : $this->walk( $value );
			if ( is_object( $data ) ) {
				$data->{$key} = $new;
			} else {
				$data[ $key ] = $new;
			}
		}
		return $data;
	}

	/**
	 * Text inside of a structure can itself be JSON or serialized.
	 *
	 * @param string $text Text.
	 */
	private function nested( string $text ): string {
		if ( preg_match( '/^(?:a|O|s|C|E):\d+:/', $text ) ) {
			if ( ! $this->concerns( $text, false ) ) {
				return $text;
			}
			$new          = $this->convert( $text, false );
			$this->unsafe = $this->unsafe || null === $new;
			return $new ?? $text;
		}
		if ( preg_match( '/^\s*(?:\{"|\[[\[{])/', $text ) ) {
			$data = json_decode( $text );
			if ( is_array( $data ) || is_object( $data ) ) {
				if ( ! $this->concerns( $text, false ) ) {
					return $text;
				}
				$new          = self::keeps_numbers( $text, $data ) ? self::json( $this->walk( $data ) ) : null;
				$this->unsafe = $this->unsafe || null === $new;
				return $new ?? $text;
			}
		}
		return $this->text( $text );
	}

	/**
	 * Whether an entry next to an ID holds the address of the copy. Only then
	 * "id" certainly means the file: {"url":"…/photo.jpg","id":12}.
	 *
	 * @param array $rows Entries of one object.
	 */
	private function has_address( array $rows ): bool {
		foreach ( $rows as $value ) {
			if ( is_string( $value ) && strlen( $value ) < 2000 && array_filter( Usage_Parser::references( $value, $this->upload_path )['paths'], array( $this, 'is_copy' ) ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Whether a key certainly holds the ID of a file, or several.
	 *
	 * @param string $key   Key.
	 * @param mixed  $value Value.
	 * @param array  $rows  All entries of the object.
	 * @param bool   $media Whether the object describes the copy.
	 */
	private function is_reference( string $key, $value, array $rows, bool $media ): bool {
		if ( is_object( $value ) || ( is_array( $value ) && array_filter( $value, static fn( $item ): bool => ! is_scalar( $item ) ) ) ) {
			return false;
		}
		$field = $rows[ '_' . $key ] ?? '';
		if ( is_string( $field ) && str_starts_with( $field, 'field_' ) ) {
			// Without the plugin for the fields their type is unknown.
			return self::is_known_field( $field );
		}
		return (bool) preg_match( self::SURE_KEYS, $key ) || ( $media && preg_match( self::LIKELY_KEYS, $key ) );
	}

	/**
	 * Whether a custom field (ACF) certainly holds media.
	 *
	 * @param string $key Field key.
	 */
	public static function is_known_field( string $key ): bool {
		$field = function_exists( 'acf_get_field' ) ? acf_get_field( $key ) : null;
		return is_array( $field ) && ! empty( $field['type'] ) && Usage_Parser::is_media_field( $key );
	}

	/**
	 * Blocks, HTML and shortcodes.
	 *
	 * @param string $text Text.
	 */
	private function text( string $text ): string {
		// Attributes of blocks.
		$text = preg_replace_callback(
			'/(<!--\s+wp:)([a-z][a-z0-9_-]*(?:\/[a-z][a-z0-9_-]*)?)(\s+)(\{.*?\})(\s+\/?-->)/s',
			function ( array $part ): string {
				$data = json_decode( $part[4] );
				if ( ! is_object( $data ) ) {
					return $part[0];
				}
				$exact = self::keeps_numbers( $part[4], $data );
				$old   = self::json( $data );
				$new   = self::json( $this->walk( $data, $part[2] ) );
				if ( $new !== $old && ! $exact ) {
					$this->unsafe = true;
				}
				return null === $new || $new === $old ? $part[0] : $part[1] . $part[2] . $part[3] . self::block_json( $data ) . $part[5];
			},
			$text
		) ?? $this->failed( $text );

		// Old galleries repeat the ID in the image tag.
		$text = preg_replace_callback(
			'/<(?:img|a|li|figure)\b[^>]*>/i',
			function ( array $part ): string {
				if ( ! $this->concerns( $part[0], false ) ) {
					return $part[0];
				}
				return (string) preg_replace( '/(\bdata-id=["\']|[?&;]attachment_id=)' . $this->from . '(?!\d)/', '${1}' . $this->to, $part[0] );
			},
			$text
		) ?? $this->failed( $text );

		$text = preg_replace( '/\b(wp-image-|attachment_)' . $this->from . '(?!\d)/', '${1}' . $this->to, $text ) ?? $this->failed( $text );

		// Attributes of shortcodes, also with quotes as HTML entities.
		$quote = '(?:["\']|&quot;|&#0?34;|&#8221;|&#8243;)';
		$text  = preg_replace_callback(
			'/(?<![\w-])((?:[\w-]*(?:gallery|image|media|attachment)[_-]?ids|[\w-]*(?:image|media|attachment|logo|photo)_id)=' . $quote . ')([\d\s,]+)(?=' . $quote . ')/i',
			fn( array $part ): string => $part[1] . $this->numbers( $part[2] ),
			$text
		) ?? $this->failed( $text );
		// A plain "ids" is only known in these two: elsewhere it can be categories.
		$text = preg_replace_callback(
			'/\[(?:gallery|playlist)\b[^\]]*\]/i',
			fn( array $tag ): string => (string) preg_replace_callback(
				'/(?<![\w-])(ids=' . $quote . '?)([\d\s,]+)/i',
				fn( array $part ): string => $part[1] . $this->numbers( $part[2] ),
				$tag[0]
			),
			$text
		) ?? $this->failed( $text );
		return $this->addresses( $text );
	}

	/**
	 * A pattern gave up, for example on a very long text.
	 *
	 * @param string $text Text before.
	 */
	private function failed( string $text ): string {
		$this->unsafe = true;
		return $text;
	}

	/**
	 * Replaces the addresses of the copy and of its sizes. The same path on
	 * another website stays, and the value is then refused.
	 *
	 * @param string $text Text.
	 */
	private function addresses( string $text ): string {
		$slash = '(?:\\\\*\/)';
		$hosts = implode( '|', array_map( static fn( string $host ): string => preg_quote( $host, '#' ), $this->hosts ) );
		$start = '(?:(?:https?:)?' . $slash . '{2}(?i:' . $hosts . ')' . $slash . '|(?<![^\s"\'=(,;>|])' . $slash . '?)';
		foreach ( $this->paths as $from => $to ) {
			$from = (string) $from;
			foreach ( array_unique( array( $from, self::encode( $from ), strtolower( self::encode( $from ) ) ) ) as $spelling ) {
				if ( false === stripos( $text, basename( $spelling ) ) ) {
					continue;
				}
				$rule = '#(' . $start . str_replace( '/', $slash, preg_quote( $this->upload_path, '#' ) ) . ')(' . $slash . ')' . str_replace( '/', $slash, preg_quote( $spelling, '#' ) ) . '(?![\w.%-]*[\w%-])#';
				$text = preg_replace_callback(
					$rule,
					static fn( array $part ): string => $part[1] . $part[2] . str_replace( '/', $part[2], $spelling === $from ? $to : self::encode( $to ) ),
					$text
				) ?? $this->failed( $text );
			}
		}
		return $text;
	}

	/**
	 * Path as it appears in an encoded address.
	 *
	 * @param string $path Path.
	 */
	private static function encode( string $path ): string {
		return implode( '/', array_map( 'rawurlencode', explode( '/', $path ) ) );
	}

	/**
	 * Attributes inside of a block comment, escaped like WordPress does.
	 *
	 * @param object $data Attributes.
	 */
	private static function block_json( object $data ): string {
		// phpcs:ignore WordPress.WP.AlternativeFunctions.json_encode_json_encode -- Same as serialize_block_attributes().
		$json = (string) json_encode( $data, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION );
		return str_replace( array( '\\\\', '--', '<', '>', '&', '\\"' ), array( '\\u005c', '\\u002d\\u002d', '\\u003c', '\\u003e', '\\u0026', '\\u0022' ), $json );
	}
}
