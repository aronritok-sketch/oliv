<?php
/**
 * Áron, 16 December: „itt a visszajátszó nagyon-nagyon-nagyon nehezen töltődik be. Ez így nem szép.”
 *
 * The teacher's browser records in pieces (MediaRecorder): the file is a fragmented MP4 – a short table at the start
 * without the samples, then hundreds of small fragments (moof + mdat). Chrome plays it, but Safari (every iPhone) first
 * walks through all the fragments to learn how long it is and where things are, one range request each – through
 * WordPress every time –, so the replay took ages to start and the length showed „--:--”.
 *
 * After a recording is finished, this rewrites it once into a plain MP4 with the full table in front („faststart”):
 * the same pictures and sound, byte for byte (nothing is encoded again), only the order of the boxes changes. The
 * player then knows the length and every position from the first few hundred kilobytes, starts at once and jumps
 * anywhere. Pure PHP (no ffmpeg on the server): ftyp + moov (stts, ctts, stss, stsc, stsz, stco/co64 built from the
 * fragments' trun boxes) + one mdat with the fragments' data in their order. The new file replaces the old one only
 * when it was written whole; a file it can't read stays as it was (and is not tried again).
 */

defined( 'ABSPATH' ) || exit;

class OYS_Live_Fast {

	const LOCK = 'oys_live_fast_lock';

	/** 2: reads past a damaged piece, never replaces a file with a shorter one, measures the real length (30 December). */
	const VERSION = 2;

	/** The length (seconds) of the last file remux() wrote, and how many damaged bytes it stepped over. */
	public static $seconds = 0;
	public static $skipped = 0;

	public static function init() {
		add_action( 'oys_frequent', array( __CLASS__, 'run' ) );
	}

	/** One finished MP4 recording per run (the newest first), a couple of minutes after its last piece arrived. */
	public static function run() {
		if ( ! class_exists( 'OYS_Live' ) || get_transient( self::LOCK ) ) {
			return;
		}
		global $wpdb;
		$rows = $wpdb->get_results( 'SELECT session_id, recordings FROM ' . OYS_Live::table() . " WHERE recordings LIKE '%finished%' ORDER BY session_id DESC LIMIT 200" );
		foreach ( (array) $rows as $row ) {
			$session = OYS_Schedule::get( (int) $row->session_id );
			foreach ( OYS_Live::recordings( $row ) as $r ) {
				// rewritten already (before the fast addresses): its fast address, while the replay days last
				if ( 1 === (int) ( $r['fast'] ?? 0 ) && ! isset( $r['pub'] ) && $session && OYS_Live::replay_open( $session ) ) {
					OYS_Live::publish_rec( (int) $row->session_id, $r );
				}
				// Áron, 30 December (100 minutes on the button, 16 in the player): a rewritten one without its measured length gets
				// it now – the button then says how long the video really is
				if ( 1 === (int) ( $r['fast'] ?? 0 ) && ! isset( $r['media'] ) && 'finished' === ( $r['status'] ?? '' ) ) {
					$sec = self::duration( OYS_Live::rec_dir() . '/' . $r['file'] );
					if ( $sec > 0 ) {
						OYS_Live::set_rec_fields( (int) $row->session_id, $r['id'], self::length_fields( $r, $sec ) );
					}
				}
				// a failed one is tried once more by this version (it reads past a damaged piece and never keeps a shorter file)
				$again = -1 === (int) ( $r['fast'] ?? 0 ) && (int) ( $r['fast_v'] ?? 0 ) < self::VERSION;
				if ( 'finished' !== ( $r['status'] ?? '' ) || ( isset( $r['fast'] ) && ! $again ) || 0 !== strpos( (string) ( $r['mime'] ?? '' ), 'video/mp4' ) || time() - (int) ( $r['last'] ?? 0 ) < 120 ) {
					continue;
				}
				set_transient( self::LOCK, 1, 30 * MINUTE_IN_SECONDS );
				self::one( (int) $row->session_id, $r );
				delete_transient( self::LOCK );
				return;
			}
		}
	}

	/** @return true|WP_Error */
	public static function one( $session_id, array $r ) {
		$path = OYS_Live::rec_dir() . '/' . $r['file'];
		$tmp  = $path . '.fast';
		if ( function_exists( 'set_time_limit' ) ) {
			@set_time_limit( 0 ); // phpcs:ignore WordPress.PHP.NoSilencedErrors -- a big file may take a minute
		}
		wp_raise_memory_limit( 'admin' );
		$res = is_file( $path ) ? self::remux( $path, $tmp ) : new WP_Error( 'oys_fast', 'The file is missing.' );
		if ( 'skip' === $res ) {
			$res = true; // already a plain MP4
		} elseif ( true === $res && ! @rename( $tmp, $path ) ) { // phpcs:ignore WordPress.PHP.NoSilencedErrors
			$res = new WP_Error( 'oys_fast', 'The new file could not replace the old one.' );
		}
		if ( is_file( $tmp ) ) {
			@unlink( $tmp ); // phpcs:ignore WordPress.PHP.NoSilencedErrors
		}
		clearstatcache();
		$fields = true === $res ? array( 'fast' => 1, 'bytes' => (int) @filesize( $path ) ) : array( 'fast' => -1 ); // phpcs:ignore WordPress.PHP.NoSilencedErrors
		$fields['fast_v'] = self::VERSION;
		$sec              = true === $res && is_file( $path ) ? self::duration( $path ) : 0;
		if ( $sec > 0 ) {
			$fields = array_merge( $fields, self::length_fields( $r, $sec ) );
		}
		if ( true === $res && self::$skipped ) {
			oys_log( 'A damaged piece of a recording was stepped over', array( 'session' => (int) $session_id, 'rec' => $r['id'], 'bytes' => self::$skipped ) );
		}
		$fields['codecs'] = is_file( $path ) ? implode( ',', self::codecs( $path ) ) : '';
		OYS_Live::set_rec_fields( $session_id, $r['id'], $fields );
		if ( true === $res ) {
			OYS_Live::publish_rec( $session_id, array_merge( $r, $fields ) );
		}
		if ( true !== $res ) {
			oys_log( 'Recording could not be made quick to start', array( 'session' => (int) $session_id, 'rec' => $r['id'], 'error' => $res->get_error_message() ) );
		}
		return $res;
	}

	/**
	 * The minutes on the button from the video itself (not from the clock between start and stop), the clock's minutes
	 * kept as „wall”: when they differ a lot, the recording stopped early and the teacher's page says so.
	 */
	public static function length_fields( array $r, $seconds ) {
		$wall = (int) ( $r['wall'] ?? $r['minutes'] ?? 0 );
		return array( 'media' => (int) round( $seconds ), 'minutes' => max( 1, (int) round( $seconds / 60 ) ), 'wall' => $wall );
	}

	/** The length of a plain MP4 in seconds (its mvhd), 0 when it has none (a fragmented one says 0). */
	public static function duration( $file ) {
		$size = (int) @filesize( $file ); // phpcs:ignore WordPress.PHP.NoSilencedErrors
		$f    = $size ? fopen( $file, 'rb' ) : false; // phpcs:ignore WordPress.WP.AlternativeFunctions
		if ( ! $f ) {
			return 0;
		}
		$moov = self::find( self::top( $f, $size ), 'moov' );
		$out  = 0;
		if ( $moov && $moov[2] < 64 * 1048576 ) {
			fseek( $f, $moov[1] );
			$m    = fread( $f, $moov[2] );
			$mvhd = self::find( self::kids( $m, $moov[3], strlen( $m ) ), 'mvhd' );
			if ( $mvhd ) {
				$p  = $mvhd[1] + $mvhd[3];
				$v  = ord( $m[ $p ] );
				$ts = self::u32( $m, $p + ( 1 === $v ? 20 : 12 ) );
				$du = 1 === $v ? self::u64( $m, $p + 24 ) : self::u32( $m, $p + 16 );
				$out = $ts ? $du / $ts : 0;
			}
		}
		fclose( $f );
		return $out;
	}

	/** The sample entries of the tracks (e.g. avc1, mp4a – or vp09, Opus): what a player has to decode. */
	public static function codecs( $file ) {
		$size = (int) @filesize( $file ); // phpcs:ignore WordPress.PHP.NoSilencedErrors
		$f    = $size ? fopen( $file, 'rb' ) : false; // phpcs:ignore WordPress.WP.AlternativeFunctions
		if ( ! $f ) {
			return array();
		}
		$moov = self::find( self::top( $f, $size ), 'moov' );
		$out  = array();
		if ( $moov && $moov[2] < 64 * 1048576 ) {
			fseek( $f, $moov[1] );
			$m = fread( $f, $moov[2] );
			$p = 0;
			while ( false !== ( $p = strpos( $m, 'stsd', $p ) ) ) {
				$out[] = trim( substr( $m, $p + 16, 4 ) );
				$p    += 4;
			}
		}
		fclose( $f );
		return array_values( array_unique( array_filter( $out ) ) );
	}

	/* ---------- reading boxes ---------- */

	private static function u32( $s, $p ) {
		return unpack( 'N', substr( $s, $p, 4 ) )[1];
	}

	private static function s32( $s, $p ) {
		$v = self::u32( $s, $p );
		return $v >= 0x80000000 ? $v - 0x100000000 : $v;
	}

	private static function u64( $s, $p ) {
		return self::u32( $s, $p ) * 4294967296 + self::u32( $s, $p + 4 );
	}

	/** The boxes in $s between $from and $to: [type, start, size, header length]. */
	private static function kids( $s, $from, $to ) {
		$out = array();
		$p   = $from;
		while ( $p + 8 <= $to ) {
			$size = self::u32( $s, $p );
			$type = substr( $s, $p + 4, 4 );
			$hdr  = 8;
			if ( 1 === $size ) {
				$size = self::u64( $s, $p + 8 );
				$hdr  = 16;
			} elseif ( 0 === $size ) {
				$size = $to - $p;
			}
			if ( $size < $hdr || $p + $size > $to ) {
				break;
			}
			$out[] = array( $type, $p, $size, $hdr );
			$p    += $size;
		}
		return $out;
	}

	private static function find( array $kids, $type ) {
		foreach ( $kids as $k ) {
			if ( $k[0] === $type ) {
				return $k;
			}
		}
		return null;
	}

	/** The top-level boxes of the file. */
	private static function top( $f, $size ) {
		$out = array();
		$p   = 0;
		while ( $p + 8 <= $size ) {
			fseek( $f, $p );
			$h = fread( $f, 16 );
			if ( strlen( $h ) < 8 ) {
				break;
			}
			$len  = self::u32( $h, 0 );
			$type = substr( $h, 4, 4 );
			$hdr  = 8;
			if ( 1 === $len ) {
				$len = self::u64( $h, 8 );
				$hdr = 16;
			} elseif ( 0 === $len ) {
				$len = $size - $p;
			}
			if ( $len < $hdr || $p + $len > $size || ! preg_match( '/^[a-zA-Z0-9 ]{4}$/', $type ) ) {
				// a damaged piece in the middle (Áron, 30 December): on to the next whole fragment, so what comes after it is kept;
				// at the very end it is a recording cut short, and what is whole counts
				$next = $size - $p > 65536 ? self::resync( $f, $p + 1, $size ) : 0;
				if ( ! $next ) {
					break;
				}
				self::$skipped += $next - $p;
				$p              = $next;
				continue;
			}
			$out[] = array( $type, $p, $len, $hdr );
			$p    += $len;
		}
		return $out;
	}

	/** The start of the next whole fragment (moof with its mfhd, then mdat or moof) at or after $from; 0 if none. */
	private static function resync( $f, $from, $size ) {
		$pos = $from;
		while ( $pos < $size - 24 ) {
			fseek( $f, $pos );
			$blk = fread( $f, 1048576 + 32 );
			if ( strlen( $blk ) < 24 ) {
				return 0;
			}
			$i = 0;
			while ( false !== ( $i = strpos( $blk, "moof\x00\x00\x00\x10mfhd", $i ) ) ) {
				$at = $pos + $i - 4;
				$i += 4;
				if ( $at < $from || $at + 24 > $size ) {
					continue;
				}
				fseek( $f, $at );
				$h   = fread( $f, 24 );
				$len = self::u32( $h, 0 );
				if ( 16 !== self::u32( $h, 8 ) || $len < 24 || $len > 32 * 1048576 || $at + $len + 8 > $size ) {
					continue;
				}
				fseek( $f, $at + $len );
				$n = fread( $f, 8 );
				$t = substr( $n, 4, 4 );
				$l = self::u32( $n, 0 );
				if ( ( 'mdat' === $t || 'moof' === $t ) && ( 1 === $l || 0 === $l || ( $l >= 8 && $at + $len + $l <= $size ) ) ) {
					return $at;
				}
			}
			$pos += 1048576;
		}
		return 0;
	}

	/* ---------- writing boxes ---------- */

	private static function box( $type, $payload ) {
		return pack( 'N', 8 + strlen( $payload ) ) . $type . $payload;
	}

	private static function full( $type, $version, $flags, $payload ) {
		return self::box( $type, chr( $version ) . substr( pack( 'N', $flags ), 1 ) . $payload );
	}

	/** [value, value, …] → [[count, value], …] */
	private static function runs( array $values ) {
		$out  = array();
		$last = null;
		$n    = 0;
		foreach ( $values as $v ) {
			if ( $n && $v === $last ) {
				++$n;
				continue;
			}
			if ( $n ) {
				$out[] = array( $n, $last );
			}
			$last = $v;
			$n    = 1;
		}
		if ( $n ) {
			$out[] = array( $n, $last );
		}
		return $out;
	}

	private static function nums( array $a ) {
		$s = '';
		foreach ( array_chunk( $a, 8192 ) as $c ) {
			$s .= pack( 'N*', ...$c );
		}
		return $s;
	}

	/**
	 * Fragmented MP4 → plain MP4 with the table in front. @return true|'skip'|WP_Error ('skip': not fragmented)
	 */
	public static function remux( $in, $out ) {
		self::$seconds = 0;
		self::$skipped = 0;
		$size = (int) filesize( $in );
		$f    = fopen( $in, 'rb' ); // phpcs:ignore WordPress.WP.AlternativeFunctions
		if ( ! $f ) {
			return new WP_Error( 'oys_fast', 'The file could not be opened.' );
		}
		$top  = self::top( $f, $size );
		// what the boxes cover: a long unread tail means it could not be read through – the file then stays as it is (a
		// shorter copy must never replace the whole recording)
		$end = $top ? $top[ count( $top ) - 1 ][1] + $top[ count( $top ) - 1 ][2] : 0;
		if ( $size - $end > 4 * 1048576 ) {
			fclose( $f );
			return new WP_Error( 'oys_fast', sprintf( 'Only %d of %d bytes could be read.', $end, $size ) );
		}
		$ftyp = self::find( $top, 'ftyp' );
		$moov = self::find( $top, 'moov' );
		if ( ! $moov ) {
			fclose( $f );
			return new WP_Error( 'oys_fast', 'No moov box.' );
		}
		if ( ! self::find( $top, 'moof' ) ) {
			fclose( $f );
			return 'skip';
		}
		fseek( $f, $moov[1] );
		$m    = fread( $f, $moov[2] );
		$mk   = self::kids( $m, $moov[3], strlen( $m ) );
		$mvhd = self::find( $mk, 'mvhd' );
		if ( ! $mvhd ) {
			fclose( $f );
			return new WP_Error( 'oys_fast', 'No mvhd box.' );
		}
		$mv_v  = ord( $m[ $mvhd[1] + $mvhd[3] ] );
		$mv_ts = self::u32( $m, $mvhd[1] + $mvhd[3] + ( 1 === $mv_v ? 20 : 12 ) );

		// the defaults per track (mvex/trex)
		$trex = array();
		$mvex = self::find( $mk, 'mvex' );
		if ( $mvex ) {
			foreach ( self::kids( $m, $mvex[1] + $mvex[3], $mvex[1] + $mvex[2] ) as $k ) {
				if ( 'trex' === $k[0] ) {
					$p                               = $k[1] + $k[3] + 4;
					$trex[ self::u32( $m, $p ) ] = array( 'dur' => self::u32( $m, $p + 8 ), 'size' => self::u32( $m, $p + 12 ), 'flags' => self::u32( $m, $p + 16 ) );
				}
			}
		}

		// the tracks
		$tracks = array();
		foreach ( $mk as $k ) {
			if ( 'trak' !== $k[0] ) {
				continue;
			}
			$tk   = self::kids( $m, $k[1] + $k[3], $k[1] + $k[2] );
			$tkhd = self::find( $tk, 'tkhd' );
			$mdia = self::find( $tk, 'mdia' );
			if ( ! $tkhd || ! $mdia ) {
				continue;
			}
			$tv   = ord( $m[ $tkhd[1] + $tkhd[3] ] );
			$id   = self::u32( $m, $tkhd[1] + $tkhd[3] + ( 1 === $tv ? 20 : 12 ) );
			$dk   = self::kids( $m, $mdia[1] + $mdia[3], $mdia[1] + $mdia[2] );
			$mdhd = self::find( $dk, 'mdhd' );
			$hdlr = self::find( $dk, 'hdlr' );
			$minf = self::find( $dk, 'minf' );
			if ( ! $mdhd || ! $hdlr || ! $minf ) {
				continue;
			}
			$md_v = ord( $m[ $mdhd[1] + $mdhd[3] ] );
			$nk   = self::kids( $m, $minf[1] + $minf[3], $minf[1] + $minf[2] );
			$stbl = self::find( $nk, 'stbl' );
			$stsd = $stbl ? self::find( self::kids( $m, $stbl[1] + $stbl[3], $stbl[1] + $stbl[2] ), 'stsd' ) : null;
			if ( ! $stsd ) {
				continue;
			}
			$other = '';
			foreach ( $nk as $x ) {
				if ( 'stbl' !== $x[0] ) {
					$other .= substr( $m, $x[1], $x[2] );
				}
			}
			$tracks[ $id ] = array(
				'tkhd'   => substr( $m, $tkhd[1], $tkhd[2] ),
				'tkhd_v' => $tv,
				'mdhd'   => substr( $m, $mdhd[1], $mdhd[2] ),
				'mdhd_v' => $md_v,
				'ts'     => self::u32( $m, $mdhd[1] + $mdhd[3] + ( 1 === $md_v ? 20 : 12 ) ),
				'hdlr'   => substr( $m, $hdlr[1], $hdlr[2] ),
				'video'  => 'vide' === substr( $m, $hdlr[1] + $hdlr[3] + 8, 4 ),
				'minf'   => $other,
				'stsd'   => substr( $m, $stsd[1], $stsd[2] ),
				'size'   => array(),
				'dur'    => array(),
				'sync'   => array(),
				'cto'    => array(),
				'chunks' => array(), // [original offset, samples]
				'next'   => null,     // the decode time the next fragment should start at
				'start'  => null,
			);
		}
		if ( ! $tracks ) {
			fclose( $f );
			return new WP_Error( 'oys_fast', 'No track.' );
		}

		// the fragments
		$mdats = array();
		foreach ( $top as $b ) {
			if ( 'mdat' === $b[0] ) {
				$mdats[] = array( $b[1] + $b[3], $b[2] - $b[3] );
				continue;
			}
			if ( 'moof' !== $b[0] ) {
				continue;
			}
			fseek( $f, $b[1] );
			$s    = fread( $f, $b[2] );
			$prev = $b[1]; // the end of the previous track fragment's data (the default base without default-base-is-moof)
			$tf_i = 0;
			foreach ( self::kids( $s, $b[3], strlen( $s ) ) as $traf ) {
				if ( 'traf' !== $traf[0] ) {
					continue;
				}
				$kk   = self::kids( $s, $traf[1] + $traf[3], $traf[1] + $traf[2] );
				$tfhd = self::find( $kk, 'tfhd' );
				if ( ! $tfhd ) {
					continue;
				}
				$p   = $tfhd[1] + $tfhd[3];
				$fl  = self::u32( $s, $p ) & 0xFFFFFF;
				$tid = self::u32( $s, $p + 4 );
				$p  += 8;
				$d   = $trex[ $tid ] ?? array( 'dur' => 0, 'size' => 0, 'flags' => 0 );
				$base = null;
				if ( $fl & 0x1 ) {
					$base = self::u64( $s, $p );
					$p   += 8;
				}
				if ( $fl & 0x2 ) {
					$p += 4;
				}
				if ( $fl & 0x8 ) {
					$d['dur'] = self::u32( $s, $p );
					$p       += 4;
				}
				if ( $fl & 0x10 ) {
					$d['size'] = self::u32( $s, $p );
					$p        += 4;
				}
				if ( $fl & 0x20 ) {
					$d['flags'] = self::u32( $s, $p );
				}
				if ( null === $base ) {
					$base = ( $fl & 0x20000 ) || 0 === $tf_i ? $b[1] : $prev;
				}
				++$tf_i;
				if ( ! isset( $tracks[ $tid ] ) ) {
					continue;
				}
				$t = &$tracks[ $tid ];
				// where this fragment starts in time: a gap or overlap goes into the previous sample's length
				$tfdt = self::find( $kk, 'tfdt' );
				if ( $tfdt ) {
					$q  = $tfdt[1] + $tfdt[3];
					$at = 1 === ord( $s[ $q ] ) ? self::u64( $s, $q + 4 ) : self::u32( $s, $q + 4 );
					if ( null === $t['start'] ) {
						$t['start'] = $at;
					} elseif ( null !== $t['next'] && $at !== $t['next'] && $t['dur'] ) {
						$last              = count( $t['dur'] ) - 1;
						$t['dur'][ $last ] = max( 1, $t['dur'][ $last ] + ( $at - $t['next'] ) );
					}
					$t['next'] = $at;
				}
				$pos = $base;
				foreach ( $kk as $tr ) {
					if ( 'trun' !== $tr[0] ) {
						continue;
					}
					$q     = $tr[1] + $tr[3];
					$v     = ord( $s[ $q ] );
					$rf    = self::u32( $s, $q ) & 0xFFFFFF;
					$n     = self::u32( $s, $q + 4 );
					$q    += 8;
					if ( $rf & 0x1 ) {
						$pos = $base + self::s32( $s, $q );
						$q  += 4;
					}
					$first = null;
					if ( $rf & 0x4 ) {
						$first = self::u32( $s, $q );
						$q    += 4;
					}
					$t['chunks'][] = array( $pos, $n );
					for ( $i = 0; $i < $n; $i++ ) {
						$du = $d['dur'];
						$sz = $d['size'];
						$sf = 0 === $i && null !== $first ? $first : $d['flags'];
						$ct = 0;
						if ( $rf & 0x100 ) {
							$du = self::u32( $s, $q );
							$q += 4;
						}
						if ( $rf & 0x200 ) {
							$sz = self::u32( $s, $q );
							$q += 4;
						}
						if ( $rf & 0x400 ) {
							$sf = self::u32( $s, $q );
							$q += 4;
						}
						if ( $rf & 0x800 ) {
							$ct = $v ? self::s32( $s, $q ) : self::u32( $s, $q );
							$q += 4;
						}
						$t['size'][] = $sz;
						$t['dur'][]  = $du;
						$t['sync'][] = ! ( $sf & 0x10000 );
						$t['cto'][]  = $ct;
						$pos        += $sz;
						if ( null !== $t['next'] ) {
							$t['next'] += $du;
						}
					}
				}
				$prev = $pos;
				unset( $t );
			}
		}
		if ( ! $mdats ) {
			fclose( $f );
			return new WP_Error( 'oys_fast', 'No mdat box.' );
		}

		// the data: every mdat's contents one after the other in a single mdat
		$payload = 0;
		foreach ( $mdats as $i => $md ) {
			$mdats[ $i ][2] = $payload; // where it goes, from the start of the new data
			$payload       += $md[1];
		}
		$map = function ( $off ) use ( $mdats ) {
			$lo = 0;
			$hi = count( $mdats ) - 1;
			while ( $lo <= $hi ) {
				$mid = ( $lo + $hi ) >> 1;
				if ( $off < $mdats[ $mid ][0] ) {
					$hi = $mid - 1;
				} elseif ( $off >= $mdats[ $mid ][0] + $mdats[ $mid ][1] ) {
					$lo = $mid + 1;
				} else {
					return $mdats[ $mid ][2] + ( $off - $mdats[ $mid ][0] );
				}
			}
			return null;
		};
		$rel = array();
		foreach ( $tracks as $id => $t ) {
			$rel[ $id ] = array();
			foreach ( $t['chunks'] as $c ) {
				$r = $map( $c[0] );
				if ( null === $r ) {
					fclose( $f );
					return new WP_Error( 'oys_fast', 'A sample is outside the data.' );
				}
				$rel[ $id ][] = $r;
			}
		}

		$ftyp_b = self::box( 'ftyp', 'isom' . pack( 'N', 512 ) . 'isom' . 'iso2' . 'avc1' . 'mp41' );
		$big    = $payload + 16 > 4294967295 - 64 * 1048576;
		$mdat_h = $big ? pack( 'N', 1 ) . 'mdat' . pack( 'NN', (int) floor( ( $payload + 16 ) / 4294967296 ), ( $payload + 16 ) % 4294967296 ) : pack( 'N', $payload + 8 ) . 'mdat';
		$build  = function ( $data_at ) use ( $tracks, $rel, $m, $mvhd, $mv_v, $mv_ts, $big ) {
			$traks = '';
			$movie = 0;
			foreach ( $tracks as $id => $t ) {
				$n        = count( $t['size'] );
				$media    = array_sum( $t['dur'] );
				$in_movie = $t['ts'] ? (int) round( $media * $mv_ts / $t['ts'] ) : 0;
				$lead     = $t['ts'] && $t['start'] ? (int) round( $t['start'] * $mv_ts / $t['ts'] ) : 0;
				$movie    = max( $movie, $in_movie + $lead );
				// stts, ctts, stss, stsz, stsc, stco
				$stts = '';
				$rs   = self::runs( $t['dur'] );
				foreach ( $rs as $x ) {
					$stts .= pack( 'NN', $x[0], $x[1] );
				}
				$stbl = $t['stsd'] . self::full( 'stts', 0, 0, pack( 'N', count( $rs ) ) . $stts );
				if ( array_filter( $t['cto'] ) ) {
					$neg  = min( $t['cto'] ) < 0;
					$ctts = '';
					$rs   = self::runs( $t['cto'] );
					foreach ( $rs as $x ) {
						$ctts .= pack( 'N', $x[0] ) . pack( 'N', $x[1] < 0 ? $x[1] + 4294967296 : $x[1] );
					}
					$stbl .= self::full( 'ctts', $neg ? 1 : 0, 0, pack( 'N', count( $rs ) ) . $ctts );
				}
				$per  = array_map( fn( $c ) => $c[1], $t['chunks'] );
				$stsc = '';
				$cnt  = 0;
				$k    = 1;
				foreach ( self::runs( $per ) as $x ) {
					$stsc .= pack( 'NNN', $k, $x[1], 1 );
					$k    += $x[0];
					++$cnt;
				}
				$stbl .= self::full( 'stsc', 0, 0, pack( 'N', $cnt ) . $stsc );
				$same  = $n && count( array_unique( $t['size'] ) ) === 1;
				$stbl .= self::full( 'stsz', 0, 0, $same ? pack( 'NN', $t['size'][0], $n ) : pack( 'NN', 0, $n ) . self::nums( $t['size'] ) );
				$offs  = array_map( fn( $r ) => $data_at + $r, $rel[ $id ] );
				if ( $big ) {
					$co = '';
					foreach ( $offs as $o ) {
						$co .= pack( 'NN', (int) floor( $o / 4294967296 ), $o % 4294967296 );
					}
					$stbl .= self::full( 'co64', 0, 0, pack( 'N', count( $offs ) ) . $co );
				} else {
					$stbl .= self::full( 'stco', 0, 0, pack( 'N', count( $offs ) ) . self::nums( $offs ) );
				}
				if ( $t['video'] && in_array( false, $t['sync'], true ) ) {
					$ss = array();
					foreach ( $t['sync'] as $i => $y ) {
						if ( $y ) {
							$ss[] = $i + 1;
						}
					}
					$stbl .= self::full( 'stss', 0, 0, pack( 'N', count( $ss ) ) . self::nums( $ss ) );
				}
				// the track's and the media's length
				$tkhd = $t['tkhd'];
				$p    = 8 + ( 1 === $t['tkhd_v'] ? 28 : 20 );
				$tkhd = 1 === $t['tkhd_v'] ? substr_replace( $tkhd, pack( 'NN', (int) floor( ( $in_movie + $lead ) / 4294967296 ), ( $in_movie + $lead ) % 4294967296 ), $p, 8 ) : substr_replace( $tkhd, pack( 'N', $in_movie + $lead ), $p, 4 );
				$mdhd = $t['mdhd'];
				$p    = 8 + ( 1 === $t['mdhd_v'] ? 24 : 16 );
				$mdhd = 1 === $t['mdhd_v'] ? substr_replace( $mdhd, pack( 'NN', (int) floor( $media / 4294967296 ), $media % 4294967296 ), $p, 8 ) : substr_replace( $mdhd, pack( 'N', $media ), $p, 4 );
				// a track that starts later than the other (its first fragment's time): an empty edit before it
				$edts = $lead ? self::box( 'edts', self::full( 'elst', 0, 0, pack( 'N', 2 ) . pack( 'NNnn', $lead, 0xFFFFFFFF, 1, 0 ) . pack( 'NNnn', $in_movie, 0, 1, 0 ) ) ) : '';
				$traks .= self::box( 'trak', $tkhd . $edts . self::box( 'mdia', $mdhd . $t['hdlr'] . self::box( 'minf', $t['minf'] . self::box( 'stbl', $stbl ) ) ) );
			}
			$mv = substr( $m, $mvhd[1], $mvhd[2] );
			$p  = $mvhd[3] + ( 1 === $mv_v ? 24 : 16 ); // v1: version/flags 4 + created 8 + modified 8 + timescale 4
			$mv = 1 === $mv_v ? substr_replace( $mv, pack( 'NN', (int) floor( $movie / 4294967296 ), $movie % 4294967296 ), $p, 8 ) : substr_replace( $mv, pack( 'N', $movie ), $p, 4 );
			return self::box( 'moov', $mv . $traks );
		};
		$moov_b = $build( 0 );
		$data   = strlen( $ftyp_b ) + strlen( $moov_b ) + strlen( $mdat_h );
		$moov_b = $build( $data );
		$mvp    = strpos( $moov_b, 'mvhd' );
		if ( false !== $mvp ) {
			$v             = ord( $moov_b[ $mvp + 4 ] );
			$du            = 1 === $v ? self::u64( $moov_b, $mvp + 28 ) : self::u32( $moov_b, $mvp + 20 );
			self::$seconds = $mv_ts ? $du / $mv_ts : 0;
		}

		$o = fopen( $out, 'wb' ); // phpcs:ignore WordPress.WP.AlternativeFunctions
		if ( ! $o ) {
			fclose( $f );
			return new WP_Error( 'oys_fast', 'The new file could not be written.' );
		}
		$ok = false !== fwrite( $o, $ftyp_b . $moov_b . $mdat_h );
		foreach ( $mdats as $md ) {
			if ( ! $ok ) {
				break;
			}
			$ok = stream_copy_to_stream( $f, $o, $md[1], $md[0] ) === $md[1];
		}
		fclose( $o );
		fclose( $f );
		clearstatcache();
		if ( ! $ok || (int) filesize( $out ) !== $data + $payload ) {
			return new WP_Error( 'oys_fast', 'The new file came out short.' );
		}
		return true;
	}
}
