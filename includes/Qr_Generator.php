<?php
/**
 * Pure-PHP ISO/IEC 18004 QR Code SVG generator (UF-06).
 *
 * Self-contained with zero runtime dependencies and zero external HTTP calls,
 * keeping Event Hub runnable without Composer `vendor/` and preventing check-in
 * codes from leaking to third-party QR image APIs.
 *
 * Encodes uppercase Alphanumeric payloads up to 38 characters using QR
 * Version 2-M (25×25 modules, 28 data codewords, 16 Reed-Solomon EC
 * codewords — ~15% error recovery for smudged/dim phone screens).
 *
 * @package event-hub
 */

declare( strict_types=1 );

namespace EventHub;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Generates crisp inline SVG QR codes for Event Hub check-in passes.
 */
final class Qr_Generator {

	/**
	 * QR Version 2 module dimension (25×25).
	 *
	 * @var int
	 */
	private const SIZE = 25;

	/**
	 * Version 2-M data codeword count.
	 *
	 * @var int
	 */
	private const DATA_CODEWORDS = 28;

	/**
	 * Version 2-M error-correction codeword count.
	 *
	 * @var int
	 */
	private const EC_CODEWORDS = 16;

	/**
	 * Maximum characters supported in Alphanumeric mode for Version 2-M.
	 * (28 data codewords * 8 - 4 mode - 9 length = 211 bits = 19 pairs * 11 + 2 = 38 chars.)
	 *
	 * @var int
	 */
	private const MAX_LEN = 38;

	/**
	 * ISO/IEC 18004 Alphanumeric character table (index = value 0..44).
	 *
	 * @var string
	 */
	private const ALNUM_TABLE = '0123456789ABCDEFGHIJKLMNOPQRSTUVWXYZ $%*+-./:';

	/**
	 * Quiet zone width in modules around the symbol.
	 *
	 * @var int
	 */
	private const QUIET_ZONE = 4;

	/**
	 * Renders a QR Code SVG for an alphanumeric payload (e.g., `EH1:<24-HEX>`).
	 * Returns '' when the payload is empty, too long, or contains unsupported
	 * characters.
	 *
	 * @param string $payload Payload to encode (uppercased automatically).
	 * @param int    $pixels  Display width/height attribute in pixels.
	 * @return string Safe SVG markup, or '' on invalid input.
	 */
	public static function svg( string $payload, int $pixels = 200 ): string {
		$matrix = self::encode_matrix( $payload );

		if ( null === $matrix ) {
			return '';
		}

		$view_size = self::SIZE + ( self::QUIET_ZONE * 2 );
		$paths     = array();

		for ( $y = 0; $y < self::SIZE; $y++ ) {
			for ( $x = 0; $x < self::SIZE; $x++ ) {
				if ( 1 === $matrix[ $y ][ $x ] ) {
					$px      = $x + self::QUIET_ZONE;
					$py      = $y + self::QUIET_ZONE;
					$paths[] = "M{$px},{$py}h1v1h-1z";
				}
			}
		}

		$px_size = max( 64, min( 1024, $pixels ) );
		$d       = implode( '', $paths );

		return sprintf(
			'<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 %1$d %1$d" width="%2$d" height="%2$d" role="img" aria-label="%3$s" shape-rendering="crispEdges"><rect width="%1$d" height="%1$d" fill="#ffffff"/><path d="%4$s" fill="#111827"/></svg>',
			$view_size,
			$px_size,
			esc_attr__( 'Event check-in QR code', 'event-hub' ),
			$d
		);
	}

	/**
	 * Builds the 25×25 QR Version 2-M module matrix (0 = light, 1 = dark).
	 * Public for structural unit testing.
	 *
	 * @param string $payload Raw alphanumeric payload.
	 * @return array<int,array<int,int>>|null
	 */
	public static function encode_matrix( string $payload ): ?array {
		$text = strtoupper( trim( $payload ) );
		$len  = strlen( $text );

		if ( 0 === $len || $len > self::MAX_LEN ) {
			return null;
		}

		$data_codewords = self::encode_alphanumeric( $text );

		if ( null === $data_codewords ) {
			return null;
		}

		$ec_codewords = self::reed_solomon( $data_codewords, self::EC_CODEWORDS );
		$all_bytes    = array_merge( $data_codewords, $ec_codewords );

		// Build base matrix with function patterns + reservation map.
		$modules  = array_fill( 0, self::SIZE, array_fill( 0, self::SIZE, 0 ) );
		$reserved = array_fill( 0, self::SIZE, array_fill( 0, self::SIZE, false ) );

		self::place_finder( $modules, $reserved, 0, 0 );
		self::place_finder( $modules, $reserved, self::SIZE - 7, 0 );
		self::place_finder( $modules, $reserved, 0, self::SIZE - 7 );
		self::place_timing( $modules, $reserved );
		self::place_alignment( $modules, $reserved, 18, 18 );
		self::reserve_format_areas( $modules, $reserved );
		self::place_data_bits( $modules, $reserved, $all_bytes );

		// Evaluate all 8 standard mask patterns and pick lowest penalty score.
		$best_score  = PHP_INT_MAX;
		$best_matrix = $modules;

		for ( $mask = 0; $mask < 8; $mask++ ) {
			$candidate = self::apply_mask( $modules, $reserved, $mask );
			self::write_format_info( $candidate, $mask );
			$score = self::penalty_score( $candidate );

			if ( $score < $best_score ) {
				$best_score  = $score;
				$best_matrix = $candidate;
			}
		}

		return $best_matrix;
	}

	/**
	 * Encodes text into Version 2-M alphanumeric data codewords (28 bytes).
	 *
	 * @param string $text Uppercase alphanumeric text.
	 * @return array<int,int>|null
	 */
	private static function encode_alphanumeric( string $text ): ?array {
		$bits  = '0010'; // Alphanumeric mode indicator.
		$len   = strlen( $text );
		$bits .= str_pad( decbin( $len ), 9, '0', STR_PAD_LEFT ); // Version 1-9 char count = 9 bits.

		for ( $i = 0; $i < $len; $i += 2 ) {
			$first = strpos( self::ALNUM_TABLE, $text[ $i ] );

			if ( false === $first ) {
				return null;
			}

			if ( $i + 1 < $len ) {
				$second = strpos( self::ALNUM_TABLE, $text[ $i + 1 ] );

				if ( false === $second ) {
					return null;
				}

				$bits .= str_pad( decbin( ( $first * 45 ) + $second ), 11, '0', STR_PAD_LEFT );
			} else {
				$bits .= str_pad( decbin( $first ), 6, '0', STR_PAD_LEFT );
			}
		}

		$capacity_bits = self::DATA_CODEWORDS * 8;
		$terminator    = min( 4, $capacity_bits - strlen( $bits ) );
		$bits         .= str_repeat( '0', max( 0, $terminator ) );

		$rem = strlen( $bits ) % 8;
		if ( 0 !== $rem ) {
			$bits .= str_repeat( '0', 8 - $rem );
		}

		$bytes = array();
		for ( $i = 0, $n = strlen( $bits ); $i < $n; $i += 8 ) {
			$bytes[] = (int) bindec( substr( $bits, $i, 8 ) );
		}

		$pad_bytes  = array( 0xEC, 0x11 );
		$pad_index  = 0;
		$byte_count = count( $bytes );

		while ( $byte_count < self::DATA_CODEWORDS ) {
			$bytes[] = $pad_bytes[ $pad_index % 2 ];
			++$pad_index;
			++$byte_count;
		}

		return $bytes;
	}

	/**
	 * Computes Reed-Solomon error correction codewords over GF(256) with
	 * primitive polynomial x^8 + x^4 + x^3 + x^2 + 1 (0x11D).
	 *
	 * @param array<int,int> $data     Data codewords.
	 * @param int            $ec_count Number of EC codewords to generate.
	 * @return array<int,int>
	 */
	private static function reed_solomon( array $data, int $ec_count ): array {
		$gen = array( 1 );

		for ( $i = 0; $i < $ec_count; $i++ ) {
			$root = self::gf_exp( $i );
			$next = array_fill( 0, count( $gen ) + 1, 0 );

			foreach ( $gen as $idx => $coef ) {
				$next[ $idx ]     ^= $coef;
				$next[ $idx + 1 ] ^= self::gf_mul( $coef, $root );
			}

			$gen = $next;
		}

		$rem = array_merge( $data, array_fill( 0, $ec_count, 0 ) );
		$n   = count( $data );

		for ( $i = 0; $i < $n; $i++ ) {
			$factor = $rem[ $i ];

			if ( 0 === $factor ) {
				continue;
			}

			for ( $j = 0; $j <= $ec_count; $j++ ) {
				$rem[ $i + $j ] ^= self::gf_mul( $gen[ $j ], $factor );
			}
		}

		return array_slice( $rem, $n, $ec_count );
	}

	/**
	 * Returns 2^exp in GF(256) modulo 0x11D.
	 *
	 * @param int $exp Exponent.
	 * @return int
	 */
	private static function gf_exp( int $exp ): int {
		$val = 1;

		for ( $i = 0; $i < $exp; $i++ ) {
			$val <<= 1;

			if ( 0 !== ( $val & 0x100 ) ) {
				$val ^= 0x11D;
			}
		}

		return $val;
	}

	/**
	 * Multiplies two elements in GF(256) modulo 0x11D.
	 *
	 * @param int $a First operand.
	 * @param int $b Second operand.
	 * @return int
	 */
	private static function gf_mul( int $a, int $b ): int {
		$res = 0;

		for ( $i = 0; $i < 8; $i++ ) {
			if ( 0 !== ( $b & 1 ) ) {
				$res ^= $a;
			}

			$carry = 0 !== ( $a & 0x80 );
			$a     = ( $a << 1 ) & 0xFF;

			if ( $carry ) {
				$a ^= 0x1D;
			}

			$b >>= 1;
		}

		return $res;
	}

	/**
	 * Places a 7×7 finder pattern and its 1-module white separator.
	 *
	 * @param array<int,array<int,int>>  $modules  Module grid.
	 * @param array<int,array<int,bool>> $reserved Reserved flags.
	 * @param int                        $left     Top-left X.
	 * @param int                        $top      Top-left Y.
	 * @return void
	 */
	private static function place_finder( array &$modules, array &$reserved, int $left, int $top ): void {
		for ( $dy = -1; $dy <= 7; $dy++ ) {
			for ( $dx = -1; $dx <= 7; $dx++ ) {
				$x = $left + $dx;
				$y = $top + $dy;

				if ( $x < 0 || $y < 0 || $x >= self::SIZE || $y >= self::SIZE ) {
					continue;
				}

				$in_outer = ( $dx >= 0 && $dx <= 6 && $dy >= 0 && $dy <= 6 );
				$is_dark  = $in_outer && (
					0 === $dx || 6 === $dx || 0 === $dy || 6 === $dy
					|| ( $dx >= 2 && $dx <= 4 && $dy >= 2 && $dy <= 4 )
				);

				$modules[ $y ][ $x ]  = $is_dark ? 1 : 0;
				$reserved[ $y ][ $x ] = true;
			}
		}
	}

	/**
	 * Places horizontal and vertical timing patterns at row/col 6.
	 *
	 * @param array<int,array<int,int>>  $modules  Module grid.
	 * @param array<int,array<int,bool>> $reserved Reserved flags.
	 * @return void
	 */
	private static function place_timing( array &$modules, array &$reserved ): void {
		for ( $i = 8; $i < self::SIZE - 8; $i++ ) {
			$dark = 0 === ( $i % 2 ) ? 1 : 0;

			$modules[6][ $i ]  = $dark;
			$reserved[6][ $i ] = true;

			$modules[ $i ][6]  = $dark;
			$reserved[ $i ][6] = true;
		}
	}

	/**
	 * Places a 5×5 alignment pattern centered at (cx, cy).
	 *
	 * @param array<int,array<int,int>>  $modules  Module grid.
	 * @param array<int,array<int,bool>> $reserved Reserved flags.
	 * @param int                        $cx       Center X.
	 * @param int                        $cy       Center Y.
	 * @return void
	 */
	private static function place_alignment( array &$modules, array &$reserved, int $cx, int $cy ): void {
		for ( $dy = -2; $dy <= 2; $dy++ ) {
			for ( $dx = -2; $dx <= 2; $dx++ ) {
				$x    = $cx + $dx;
				$y    = $cy + $dy;
				$dist = max( abs( $dx ), abs( $dy ) );

				$modules[ $y ][ $x ]  = ( 2 === $dist || 0 === $dist ) ? 1 : 0;
				$reserved[ $y ][ $x ] = true;
			}
		}
	}

	/**
	 * Reserves the two 15-bit format-info regions and sets the fixed dark module.
	 *
	 * @param array<int,array<int,int>>  $modules  Module grid.
	 * @param array<int,array<int,bool>> $reserved Reserved flags.
	 * @return void
	 */
	private static function reserve_format_areas( array &$modules, array &$reserved ): void {
		for ( $i = 0; $i < 9; $i++ ) {
			$reserved[8][ $i ] = true;
			$reserved[ $i ][8] = true;
		}

		for ( $i = self::SIZE - 8; $i < self::SIZE; $i++ ) {
			$reserved[8][ $i ] = true;
		}

		for ( $i = self::SIZE - 7; $i < self::SIZE; $i++ ) {
			$reserved[ $i ][8] = true;
		}

		// Fixed dark module at (8, 4 * version + 9) = (8, 17).
		$modules[17][8]  = 1;
		$reserved[17][8] = true;
	}

	/**
	 * Zig-zags data + EC codewords into unreserved modules (MSB first).
	 *
	 * @param array<int,array<int,int>>  $modules  Module grid.
	 * @param array<int,array<int,bool>> $reserved Reserved flags.
	 * @param array<int,int>             $bytes    Codeword bytes.
	 * @return void
	 */
	private static function place_data_bits( array &$modules, array &$reserved, array $bytes ): void {
		$total_bits = count( $bytes ) * 8;
		$bit_idx    = 0;
		$upward     = true;

		for ( $col = self::SIZE - 1; $col >= 1; $col -= 2 ) {
			if ( 6 === $col ) {
				$col = 5;
			}

			for ( $step = 0; $step < self::SIZE; $step++ ) {
				$y = $upward ? ( self::SIZE - 1 - $step ) : $step;

				for ( $offset = 0; $offset < 2; $offset++ ) {
					$x = $col - $offset;

					if ( $reserved[ $y ][ $x ] ) {
						continue;
					}

					$bit = 0;

					if ( $bit_idx < $total_bits ) {
						$byte = $bytes[ intdiv( $bit_idx, 8 ) ];
						$bit  = ( $byte >> ( 7 - ( $bit_idx % 8 ) ) ) & 1;
						++$bit_idx;
					}

					$modules[ $y ][ $x ] = $bit;
				}
			}

			$upward = ! $upward;
		}
	}

	/**
	 * Applies one of the 8 standard QR mask formulas to unreserved modules.
	 *
	 * @param array<int,array<int,int>>  $modules  Base matrix.
	 * @param array<int,array<int,bool>> $reserved Reserved flags.
	 * @param int                        $mask     Mask ID (0..7).
	 * @return array<int,array<int,int>>
	 */
	private static function apply_mask( array $modules, array $reserved, int $mask ): array {
		for ( $y = 0; $y < self::SIZE; $y++ ) {
			for ( $x = 0; $x < self::SIZE; $x++ ) {
				if ( $reserved[ $y ][ $x ] ) {
					continue;
				}

				$invert = match ( $mask ) {
					0 => 0 === ( ( $y + $x ) % 2 ),
					1 => 0 === ( $y % 2 ),
					2 => 0 === ( $x % 3 ),
					3 => 0 === ( ( $y + $x ) % 3 ),
					4 => 0 === ( ( intdiv( $y, 2 ) + intdiv( $x, 3 ) ) % 2 ),
					5 => 0 === ( ( ( $y * $x ) % 2 ) + ( ( $y * $x ) % 3 ) ),
					6 => 0 === ( ( ( ( $y * $x ) % 2 ) + ( ( $y * $x ) % 3 ) ) % 2 ),
					default => 0 === ( ( ( ( $y + $x ) % 2 ) + ( ( $y * $x ) % 3 ) ) % 2 ),
				};

				if ( $invert ) {
					$modules[ $y ][ $x ] ^= 1;
				}
			}
		}

		return $modules;
	}

	/**
	 * Computes and writes BCH(15,5) format bits for EC Level M (00) + mask ID.
	 *
	 * @param array<int,array<int,int>> $modules Module grid.
	 * @param int                       $mask    Mask ID (0..7).
	 * @return void
	 */
	private static function write_format_info( array &$modules, int $mask ): void {
		// Error correction level M = 0b00 (2 bits) + 3-bit mask ID.
		$data = ( 0b00 << 3 ) | ( $mask & 0b111 );
		$rem  = $data << 10;

		for ( $i = 14; $i >= 10; $i-- ) {
			if ( 0 !== ( $rem & ( 1 << $i ) ) ) {
				$rem ^= ( 0x537 << ( $i - 10 ) );
			}
		}

		$bits = ( ( $data << 10 ) | $rem ) ^ 0x5412;

		// Primary copy around top-left finder (ISO/IEC 18004 Figure 25:
		// LSB bit 0 at [0][8], MSB bit 14 at [8][0]).
		for ( $i = 0; $i <= 5; $i++ ) {
			$modules[ $i ][8] = ( $bits >> $i ) & 1;
		}
		$modules[7][8] = ( $bits >> 6 ) & 1;
		$modules[8][8] = ( $bits >> 7 ) & 1;
		$modules[8][7] = ( $bits >> 8 ) & 1;
		for ( $i = 9; $i < 15; $i++ ) {
			$modules[8][ 14 - $i ] = ( $bits >> $i ) & 1;
		}

		// Secondary copy along top-right ([8][24..17]) and bottom-left
		// ([18..24][8]) edges — leaves fixed dark module [17][8] untouched.
		for ( $i = 0; $i < 8; $i++ ) {
			$modules[8][ self::SIZE - 1 - $i ] = ( $bits >> $i ) & 1;
		}
		for ( $i = 8; $i < 15; $i++ ) {
			$modules[ self::SIZE - 15 + $i ][8] = ( $bits >> $i ) & 1;
		}
	}

	/**
	 * Scores a masked matrix using the ISO/IEC 18004 penalty rule (N1 + N4).
	 *
	 * @param array<int,array<int,int>> $modules Matrix.
	 * @return int
	 */
	private static function penalty_score( array $modules ): int {
		$score = 0;
		$dark  = 0;

		for ( $y = 0; $y < self::SIZE; $y++ ) {
			$run_row = 1;
			$run_col = 1;

			for ( $x = 0; $x < self::SIZE; $x++ ) {
				$dark += $modules[ $y ][ $x ];

				if ( $x > 0 ) {
					if ( $modules[ $y ][ $x ] === $modules[ $y ][ $x - 1 ] ) {
						++$run_row;
					} else {
						if ( $run_row >= 5 ) {
							$score += 3 + ( $run_row - 5 );
						}
						$run_row = 1;
					}

					if ( $modules[ $x ][ $y ] === $modules[ $x - 1 ][ $y ] ) {
						++$run_col;
					} else {
						if ( $run_col >= 5 ) {
							$score += 3 + ( $run_col - 5 );
						}
						$run_col = 1;
					}
				}
			}

			if ( $run_row >= 5 ) {
				$score += 3 + ( $run_row - 5 );
			}
			if ( $run_col >= 5 ) {
				$score += 3 + ( $run_col - 5 );
			}
		}

		// 2x2 same-color blocks.
		for ( $y = 0; $y < self::SIZE - 1; $y++ ) {
			for ( $x = 0; $x < self::SIZE - 1; $x++ ) {
				$sum = $modules[ $y ][ $x ] + $modules[ $y ][ $x + 1 ] + $modules[ $y + 1 ][ $x ] + $modules[ $y + 1 ][ $x + 1 ];
				if ( 0 === $sum || 4 === $sum ) {
					$score += 3;
				}
			}
		}

		// Dark ratio balance (N4).
		$total  = self::SIZE * self::SIZE;
		$pct    = (int) ( ( $dark * 100 ) / $total );
		$score += intdiv( abs( $pct - 50 ), 5 ) * 10;

		return $score;
	}
}
