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
		// Áron, 30 December: a recording still marked as running long after its class (the teacher's page went away while
		// it was still getting pieces) is closed
		$open = $wpdb->get_results( $wpdb->prepare( 'SELECT l.session_id, l.recordings FROM ' . OYS_Live::table() . ' l JOIN ' . OYS_Install::table( 'sessions' ) . " s ON s.id = l.session_id WHERE l.recordings LIKE %s AND s.ends_at < %s LIMIT 20", '%"status":"recording"%', oys_utc_plus( -15 * MINUTE_IN_SECONDS ) ) );
		foreach ( (array) $open as $row ) {
			$session = OYS_Schedule::get( (int) $row->session_id );
			foreach ( $session ? OYS_Live::recordings( $row ) : array() as $r ) {
				if ( 'recording' === $r['status'] && time() - (int) ( $r['last'] ?? 0 ) > 10 * MINUTE_IN_SECONDS ) {
					OYS_Live::rec_stop( $session, $r['id'], 0, true );
				}
			}
		}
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
		// then the first class that is ready is joined into one file (finish())
		$ready = $wpdb->get_results( $wpdb->prepare( 'SELECT l.session_id FROM ' . OYS_Live::table() . ' l JOIN ' . OYS_Install::table( 'sessions' ) . " s ON s.id = l.session_id WHERE l.recordings LIKE '%finished%' AND l.recordings NOT LIKE %s AND s.ends_at < %s ORDER BY s.ends_at DESC LIMIT 30", '%"status":"recording"%', oys_utc_plus( -15 * MINUTE_IN_SECONDS ) ) );
		foreach ( (array) $ready as $row ) {
			set_transient( self::LOCK, 1, 30 * MINUTE_IN_SECONDS );
			$done = self::finish( (int) $row->session_id );
			delete_transient( self::LOCK );
			if ( 'done' === $done ) {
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
		clearstatcache();
		$before = (int) @filesize( $path ); // phpcs:ignore WordPress.PHP.NoSilencedErrors
		$res    = is_file( $path ) ? self::remux( $path, $tmp ) : new WP_Error( 'oys_fast', 'The file is missing.' );
		clearstatcache();
		if ( true === $res && (int) @filesize( $path ) !== $before ) { // phpcs:ignore WordPress.PHP.NoSilencedErrors
			// a late piece came while it was being rewritten: the file stays as it is, the next run rewrites it whole
			@unlink( $tmp ); // phpcs:ignore WordPress.PHP.NoSilencedErrors
			return new WP_Error( 'oys_fast_again', 'The file grew while it was rewritten.' );
		}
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
		$mv0    = substr( $m, $mvhd[1], $mvhd[2] );
		$build  = fn( $data_at ) => self::build_moov( $tracks, $rel, $mv0, $mv_v, $mv_ts, $big, $data_at );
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

	/** The table of a plain MP4 (moov) from the tracks' samples; $rel: each chunk's place from the start of the data. */
	private static function build_moov( array $tracks, array $rel, $mv0, $mv_v, $mv_ts, $big, $data_at ) {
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
		$mv = $mv0;
		$p  = 8 + ( 1 === $mv_v ? 24 : 16 ); // v1: version/flags 4 + created 8 + modified 8 + timescale 4
		$mv = 1 === $mv_v ? substr_replace( $mv, pack( 'NN', (int) floor( $movie / 4294967296 ), $movie % 4294967296 ), $p, 8 ) : substr_replace( $mv, pack( 'N', $movie ), $p, 4 );
		return self::box( 'moov', $mv . $traks );
	}

	/* ---------- Áron, 30 December: the parts of a class joined into one file ---------- */

	/**
	 * A plain MP4 (what remux() writes): its movie header and, per track, the same shape remux() builds from the
	 * fragments – the samples' sizes, lengths, key frames and composition offsets, the chunks (absolute offsets) – plus
	 * its one mdat. @return array|WP_Error
	 */
	public static function parse_plain( $file ) {
		$size = (int) @filesize( $file ); // phpcs:ignore WordPress.PHP.NoSilencedErrors
		$f    = $size ? fopen( $file, 'rb' ) : false; // phpcs:ignore WordPress.WP.AlternativeFunctions
		if ( ! $f ) {
			return new WP_Error( 'oys_join', 'The file could not be opened.' );
		}
		$top = self::top( $f, $size );
		self::$skipped = 0;
		$moov  = self::find( $top, 'moov' );
		$mdats = array_values( array_filter( $top, fn( $b ) => 'mdat' === $b[0] ) );
		if ( ! $moov || 1 !== count( $mdats ) || self::find( $top, 'moof' ) || $moov[2] > 96 * 1048576 ) {
			fclose( $f );
			return new WP_Error( 'oys_join', 'Not a plain MP4 with one mdat.' );
		}
		fseek( $f, $moov[1] );
		$m = fread( $f, $moov[2] );
		fclose( $f );
		$mk   = self::kids( $m, $moov[3], strlen( $m ) );
		$mvhd = self::find( $mk, 'mvhd' );
		if ( ! $mvhd ) {
			return new WP_Error( 'oys_join', 'No mvhd box.' );
		}
		$mv_v   = ord( $m[ $mvhd[1] + $mvhd[3] ] );
		$mv_ts  = self::u32( $m, $mvhd[1] + $mvhd[3] + ( 1 === $mv_v ? 20 : 12 ) );
		$tracks = array();
		foreach ( $mk as $k ) {
			if ( 'trak' !== $k[0] ) {
				continue;
			}
			$tk   = self::kids( $m, $k[1] + $k[3], $k[1] + $k[2] );
			$tkhd = self::find( $tk, 'tkhd' );
			$mdia = self::find( $tk, 'mdia' );
			$dk   = $mdia ? self::kids( $m, $mdia[1] + $mdia[3], $mdia[1] + $mdia[2] ) : array();
			$mdhd = self::find( $dk, 'mdhd' );
			$hdlr = self::find( $dk, 'hdlr' );
			$minf = self::find( $dk, 'minf' );
			$nk   = $minf ? self::kids( $m, $minf[1] + $minf[3], $minf[1] + $minf[2] ) : array();
			$stbl = self::find( $nk, 'stbl' );
			if ( ! $tkhd || ! $mdhd || ! $hdlr || ! $stbl ) {
				return new WP_Error( 'oys_join', 'A track is incomplete.' );
			}
			$bk  = self::kids( $m, $stbl[1] + $stbl[3], $stbl[1] + $stbl[2] );
			$box = function ( $type ) use ( $bk, $m ) {
				$b = self::find( $bk, $type );
				return $b ? substr( $m, $b[1] + $b[3], $b[2] - $b[3] ) : null; // the payload (version/flags first)
			};
			$stsd = self::find( $bk, 'stsd' );
			$stts = $box( 'stts' );
			$stsz = $box( 'stsz' );
			$stsc = $box( 'stsc' );
			$stco = $box( 'stco' );
			$co64 = $box( 'co64' );
			if ( ! $stsd || null === $stts || null === $stsz || null === $stsc || ( null === $stco && null === $co64 ) ) {
				return new WP_Error( 'oys_join', 'A sample table is missing.' );
			}
			// sizes
			$fixed = self::u32( $stsz, 4 );
			$n     = self::u32( $stsz, 8 );
			$sizes = $fixed ? array_fill( 0, $n, $fixed ) : ( $n ? array_values( unpack( 'N' . $n, substr( $stsz, 12, 4 * $n ) ) ) : array() );
			// lengths
			$dur = array();
			$e   = self::u32( $stts, 4 );
			for ( $i = 0; $i < $e; $i++ ) {
				$c = self::u32( $stts, 8 + 8 * $i );
				$d = self::u32( $stts, 12 + 8 * $i );
				array_push( $dur, ...array_fill( 0, $c, $d ) );
			}
			// composition offsets
			$cto  = array_fill( 0, $n, 0 );
			$ctts = $box( 'ctts' );
			if ( null !== $ctts ) {
				$cv  = ord( $ctts[0] );
				$e   = self::u32( $ctts, 4 );
				$pos = 0;
				for ( $i = 0; $i < $e; $i++ ) {
					$c = self::u32( $ctts, 8 + 8 * $i );
					$o = $cv ? self::s32( $ctts, 12 + 8 * $i ) : self::u32( $ctts, 12 + 8 * $i );
					for ( $j = 0; $j < $c && $pos < $n; $j++ ) {
						$cto[ $pos++ ] = $o;
					}
				}
			}
			// key frames (no table: every sample is one)
			$stss = $box( 'stss' );
			if ( null !== $stss ) {
				$sync = array_fill( 0, $n, false );
				$e    = self::u32( $stss, 4 );
				for ( $i = 0; $i < $e; $i++ ) {
					$x = self::u32( $stss, 8 + 4 * $i ) - 1;
					if ( $x >= 0 && $x < $n ) {
						$sync[ $x ] = true;
					}
				}
			} else {
				$sync = array_fill( 0, $n, true );
			}
			// chunks
			$offs = array();
			if ( null !== $co64 ) {
				$e = self::u32( $co64, 4 );
				for ( $i = 0; $i < $e; $i++ ) {
					$offs[] = self::u64( $co64, 8 + 8 * $i );
				}
			} else {
				$e    = self::u32( $stco, 4 );
				$offs = $e ? array_values( unpack( 'N' . $e, substr( $stco, 8, 4 * $e ) ) ) : array();
			}
			$runs = array();
			$e    = self::u32( $stsc, 4 );
			for ( $i = 0; $i < $e; $i++ ) {
				$runs[] = array( self::u32( $stsc, 8 + 12 * $i ), self::u32( $stsc, 12 + 12 * $i ), self::u32( $stsc, 16 + 12 * $i ) );
			}
			$chunks = array();
			$total  = 0;
			foreach ( $offs as $ci => $off ) {
				$per = 0;
				foreach ( $runs as $r ) {
					if ( $r[0] <= $ci + 1 ) {
						$per = $r[1];
					}
				}
				$chunks[] = array( $off, $per );
				$total   += $per;
			}
			if ( $total !== $n || count( $dur ) !== $n || array_filter( $runs, fn( $r ) => 1 !== $r[2] ) ) {
				return new WP_Error( 'oys_join', 'The sample tables do not agree.' );
			}
			// a track that starts later (an empty edit first)
			$start = 0;
			$md_v  = ord( $m[ $mdhd[1] + $mdhd[3] ] );
			$ts    = self::u32( $m, $mdhd[1] + $mdhd[3] + ( 1 === $md_v ? 20 : 12 ) );
			$edts  = self::find( $tk, 'edts' );
			$elst  = $edts ? self::find( self::kids( $m, $edts[1] + $edts[3], $edts[1] + $edts[2] ), 'elst' ) : null;
			if ( $elst ) {
				$q  = $elst[1] + $elst[3];
				$ev = ord( $m[ $q ] );
				if ( self::u32( $m, $q + 4 ) >= 1 ) {
					$sd = 1 === $ev ? self::u64( $m, $q + 8 ) : self::u32( $m, $q + 8 );
					$mt = 1 === $ev ? self::u64( $m, $q + 16 ) : self::u32( $m, $q + 12 );
					if ( ( 1 === $ev ? 18446744073709551615 : 0xFFFFFFFF ) == $mt || $mt < 0 ) { // phpcs:ignore Universal.Operators.StrictComparisons -- -1 read unsigned
						$start = $mv_ts ? (int) round( $sd * $ts / $mv_ts ) : 0;
					}
				}
			}
			$other = '';
			foreach ( $nk as $x ) {
				if ( 'stbl' !== $x[0] ) {
					$other .= substr( $m, $x[1], $x[2] );
				}
			}
			$tv       = ord( $m[ $tkhd[1] + $tkhd[3] ] );
			$tracks[] = array(
				'tkhd'   => substr( $m, $tkhd[1], $tkhd[2] ),
				'tkhd_v' => $tv,
				'mdhd'   => substr( $m, $mdhd[1], $mdhd[2] ),
				'mdhd_v' => $md_v,
				'ts'     => $ts,
				'hdlr'   => substr( $m, $hdlr[1], $hdlr[2] ),
				'video'  => 'vide' === substr( $m, $hdlr[1] + $hdlr[3] + 8, 4 ),
				'minf'   => $other,
				'stsd'   => substr( $m, $stsd[1], $stsd[2] ),
				'size'   => $sizes,
				'dur'    => $dur,
				'sync'   => $sync,
				'cto'    => $cto,
				'chunks' => $chunks,
				'start'  => $start,
			);
		}
		if ( ! $tracks ) {
			return new WP_Error( 'oys_join', 'No track.' );
		}
		// the picture first, then the sound: Chrome writes them in either order (whichever arrived first), parts are matched
		// by kind
		usort( $tracks, fn( $a, $b ) => (int) $b['video'] <=> (int) $a['video'] );
		return array( 'mv' => substr( $m, $mvhd[1], $mvhd[2] ), 'mv_v' => $mv_v, 'mv_ts' => $mv_ts, 'tracks' => $tracks, 'mdat' => array( $mdats[0][1] + $mdats[0][3], $mdats[0][2] - $mdats[0][3] ) );
	}

	/** What a player needs to decode the file, per track (kind, timescale, sample entry): parts with the same can be joined. */
	public static function sig( $file ) {
		$size = (int) @filesize( $file ); // phpcs:ignore WordPress.PHP.NoSilencedErrors
		$f    = $size ? fopen( $file, 'rb' ) : false; // phpcs:ignore WordPress.WP.AlternativeFunctions
		if ( ! $f ) {
			return '';
		}
		$moov = self::find( self::top( $f, $size ), 'moov' );
		$out  = array();
		if ( $moov && $moov[2] < 96 * 1048576 ) {
			fseek( $f, $moov[1] );
			$m = fread( $f, $moov[2] );
			foreach ( self::kids( $m, $moov[3], strlen( $m ) ) as $k ) {
				if ( 'trak' !== $k[0] ) {
					continue;
				}
				$t = substr( $m, $k[1], $k[2] );
				$h = strpos( $t, 'hdlr' );
				$d = strpos( $t, 'mdhd' );
				$s = strpos( $t, 'stsd' );
				if ( false === $h || false === $d || false === $s ) {
					fclose( $f );
					return '';
				}
				$dv    = ord( $t[ $d + 4 ] );
				$out[] = substr( $t, $h + 12, 4 ) . self::u32( $t, $d + 4 + ( 1 === $dv ? 20 : 12 ) ) . substr( $t, $s - 4, self::u32( $t, $s - 4 ) );
			}
		}
		fclose( $f );
		sort( $out ); // in whichever order the tracks were written
		return $out ? md5( implode( '|', $out ) ) : '';
	}

	/**
	 * Plain MP4 parts (the same camera and settings, see sig()) → one plain MP4, the table in front, nothing encoded
	 * again: the parts' samples one after the other, each part starting where the one before it ended (picture and sound
	 * together, so they stay in step however many parts there are). @return true|WP_Error
	 */
	public static function join( array $files, $out ) {
		self::$seconds = 0;
		$parts         = array();
		foreach ( $files as $file ) {
			$p = self::parse_plain( $file );
			if ( is_wp_error( $p ) ) {
				return $p;
			}
			$parts[] = $p;
		}
		if ( ! $parts ) {
			return new WP_Error( 'oys_join', 'Nothing to join.' );
		}
		$first = $parts[0];
		foreach ( $parts as $p ) {
			if ( count( $p['tracks'] ) !== count( $first['tracks'] ) ) {
				return new WP_Error( 'oys_join', 'The parts have different tracks.' );
			}
			foreach ( $p['tracks'] as $k => $t ) {
				if ( $t['stsd'] !== $first['tracks'][ $k ]['stsd'] || $t['ts'] !== $first['tracks'][ $k ]['ts'] || $t['video'] !== $first['tracks'][ $k ]['video'] ) {
					return new WP_Error( 'oys_join', 'The parts were recorded differently.' );
				}
				foreach ( $t['chunks'] as $c ) {
					if ( $c[0] < $p['mdat'][0] || $c[0] >= $p['mdat'][0] + $p['mdat'][1] ) {
						return new WP_Error( 'oys_join', 'A sample is outside the data.' );
					}
				}
			}
		}
		$tracks  = array();
		$rel     = array();
		$payload = 0;
		$at      = 0.0; // where the next part starts (seconds)
		foreach ( $parts as $p ) {
			$span = 0.0;
			foreach ( $p['tracks'] as $k => $t ) {
				$span = max( $span, $t['ts'] ? ( $t['start'] + array_sum( $t['dur'] ) ) / $t['ts'] : 0 );
				if ( ! isset( $tracks[ $k ] ) ) {
					$tracks[ $k ] = array_merge( $t, array( 'size' => array(), 'dur' => array(), 'sync' => array(), 'cto' => array(), 'chunks' => array() ) );
					$rel[ $k ]    = array();
				}
				$c = &$tracks[ $k ];
				if ( $c['dur'] && $t['size'] ) {
					// the gap (or overlap) up to where this part's track starts goes into the last sample's length
					$want = (int) round( ( $at + $t['start'] / $t['ts'] ) * $t['ts'] );
					$end  = $c['start'] + array_sum( $c['dur'] );
					$last = count( $c['dur'] ) - 1;
					$c['dur'][ $last ] = max( 1, $c['dur'][ $last ] + ( $want - $end ) );
				} elseif ( ! $c['dur'] && $t['size'] ) {
					$c['start'] = (int) round( ( $at + $t['start'] / $t['ts'] ) * $t['ts'] );
				}
				array_push( $c['size'], ...$t['size'] );
				array_push( $c['dur'], ...$t['dur'] );
				array_push( $c['sync'], ...$t['sync'] );
				array_push( $c['cto'], ...$t['cto'] );
				foreach ( $t['chunks'] as $ch ) {
					$c['chunks'][] = $ch;
					$rel[ $k ][]   = $payload + ( $ch[0] - $p['mdat'][0] );
				}
				unset( $c );
			}
			$payload += $p['mdat'][1];
			$at      += $span;
		}
		$mv_ts  = $first['mv_ts'];
		$ftyp_b = self::box( 'ftyp', 'isom' . pack( 'N', 512 ) . 'isom' . 'iso2' . 'avc1' . 'mp41' );
		$big    = $payload + 16 > 4294967295 - 64 * 1048576;
		$mdat_h = $big ? pack( 'N', 1 ) . 'mdat' . pack( 'NN', (int) floor( ( $payload + 16 ) / 4294967296 ), ( $payload + 16 ) % 4294967296 ) : pack( 'N', $payload + 8 ) . 'mdat';
		$moov_b = self::build_moov( $tracks, $rel, $first['mv'], $first['mv_v'], $mv_ts, $big, 0 );
		$data   = strlen( $ftyp_b ) + strlen( $moov_b ) + strlen( $mdat_h );
		$moov_b = self::build_moov( $tracks, $rel, $first['mv'], $first['mv_v'], $mv_ts, $big, $data );
		$mvp    = strpos( $moov_b, 'mvhd' );
		if ( false !== $mvp ) {
			$v             = ord( $moov_b[ $mvp + 4 ] );
			$du            = 1 === $v ? self::u64( $moov_b, $mvp + 28 ) : self::u32( $moov_b, $mvp + 20 );
			self::$seconds = $mv_ts ? $du / $mv_ts : 0;
		}
		$o = fopen( $out, 'wb' ); // phpcs:ignore WordPress.WP.AlternativeFunctions
		if ( ! $o ) {
			return new WP_Error( 'oys_join', 'The new file could not be written.' );
		}
		$ok = false !== fwrite( $o, $ftyp_b . $moov_b . $mdat_h );
		foreach ( $files as $i => $file ) {
			$f  = $ok ? fopen( $file, 'rb' ) : false; // phpcs:ignore WordPress.WP.AlternativeFunctions
			$ok = $f && stream_copy_to_stream( $f, $o, $parts[ $i ]['mdat'][1], $parts[ $i ]['mdat'][0] ) === $parts[ $i ]['mdat'][1];
			if ( $f ) {
				fclose( $f );
			}
			if ( ! $ok ) {
				break;
			}
		}
		fclose( $o );
		clearstatcache();
		if ( ! $ok || (int) filesize( $out ) !== $data + $payload ) {
			@unlink( $out ); // phpcs:ignore WordPress.PHP.NoSilencedErrors
			return new WP_Error( 'oys_join', 'The new file came out short.' );
		}
		return true;
	}

	/**
	 * After class (Áron, 30 December: „akár duplán is mentsünk … az óra végén miután össze van fésülve egy fájlba, akkor
	 * legyen ez”): when nothing is recording any more, every part is rewritten and nothing more has come for two minutes,
	 * the parts of the recording are joined into one file, so are the backup's segments; the more complete of the two is
	 * the one people watch (the backup only when it is more than a minute longer – or the only one). When the recording
	 * is the complete one, the backup's file goes. With „to the Drive by itself”, the class goes there as one file.
	 * @return string done|wait|nothing
	 */
	public static function finish( $session_id ) {
		$recs = OYS_Live::recordings( OYS_Live::row( $session_id ) );
		if ( ! array_filter( $recs, fn( $r ) => 'finished' === $r['status'] && empty( $r['merged'] ) && empty( $r['fin'] ) ) ) {
			return 'nothing';
		}
		foreach ( $recs as $r ) {
			$open = 'finished' === $r['status'] && empty( $r['merged'] );
			if ( 'recording' === $r['status'] || ( $open && 0 === strpos( (string) $r['mime'], 'video/mp4' ) && ! isset( $r['fast'] ) )
				|| ( in_array( $r['drive'] ?? '', array( 'queued', 'uploading' ), true ) && class_exists( 'OYS_Drive' ) && OYS_Drive::connected() ) || ( $open && time() - (int) ( $r['last'] ?? 0 ) < 120 ) ) {
				return 'wait';
			}
		}
		$by = array( 'main' => array(), 'backup' => array() );
		foreach ( $recs as $r ) {
			if ( 'finished' === $r['status'] && empty( $r['merged'] ) && is_file( OYS_Live::rec_dir() . '/' . $r['file'] ) ) {
				$by[ 'backup' === ( $r['role'] ?? '' ) ? 'backup' : 'main' ][] = $r;
			}
		}
		foreach ( $by as $role => $list ) {
			usort( $list, fn( $a, $b ) => (int) $a['started'] <=> (int) $b['started'] );
			$runs = array();
			$cur  = array();
			$sig  = '';
			foreach ( $list as $r ) {
				$g = 1 === (int) ( $r['fast'] ?? 0 ) ? self::sig( OYS_Live::rec_dir() . '/' . $r['file'] ) : '';
				if ( $cur && ( '' === $g || $g !== $sig ) ) {
					$runs[] = $cur;
					$cur    = array();
				}
				$cur[] = $r;
				$sig   = $g;
				if ( '' === $g ) {
					$runs[] = $cur; // a WebM or one that could not be rewritten stays a part of its own
					$cur    = array();
				}
			}
			if ( $cur ) {
				$runs[] = $cur;
			}
			$out = array();
			foreach ( $runs as $run ) {
				// parts already on the Drive stay parts (the Drive has them as they are)
				$joined = count( $run ) > 1 && ! array_filter( $run, fn( $r ) => 'done' === ( $r['drive'] ?? '' ) ) ? self::join_run( $session_id, $role, $run ) : null;
				if ( $joined ) {
					$out[] = $joined;
				} else {
					array_push( $out, ...$run );
				}
			}
			$by[ $role ] = $out;
		}
		$len  = fn( $list ) => array_sum( array_map( fn( $r ) => isset( $r['media'] ) ? (int) $r['media'] : 60 * (int) $r['minutes'], $list ) );
		$main = $len( $by['main'] );
		$back = $len( $by['backup'] );
		$use  = $by['backup'] && ( ! $by['main'] || $back > $main + 60 );
		OYS_Live::with_lock( $session_id, function () use ( $session_id, $use ) {
			$recs = OYS_Live::recordings( OYS_Live::row( $session_id ) );
			foreach ( $recs as $i => $r ) {
				if ( 'finished' !== $r['status'] || ! empty( $r['merged'] ) ) {
					continue;
				}
				$b               = 'backup' === ( $r['role'] ?? '' );
				$recs[ $i ]['fin'] = 1;
				unset( $recs[ $i ]['primary'], $recs[ $i ]['alt'] );
				if ( $use && $b ) {
					$recs[ $i ]['primary'] = 1;
				} elseif ( $use ) {
					$recs[ $i ]['alt'] = 1;
				} elseif ( $b ) {
					$recs[ $i ]['status'] = 'dropped'; // the recording is complete: the backup is not needed
				}
			}
			OYS_Live::save_recs( $session_id, $recs );
		} );
		if ( ! $use ) {
			foreach ( $by['backup'] as $r ) {
				OYS_Live::delete_rec_files( $r, true );
			}
		}
		oys_log( 'Class recording finished', array( 'session' => (int) $session_id, 'recording_s' => $main, 'backup_s' => $back, 'shown' => $use ? 'backup' : 'recording' ) );
		$session = OYS_Schedule::get( $session_id );
		if ( $session && ! OYS_Live::is_test( $session ) && 'drive' === OYS_Live::rec_after() && class_exists( 'OYS_Drive' ) && OYS_Drive::connected() ) {
			foreach ( OYS_Live::watchable( OYS_Live::row( $session_id ) ) as $r ) {
				if ( '' === (string) ( $r['drive'] ?? '' ) ) {
					OYS_Drive::queue( $session_id, $r['id'] ); // „automatikusan drive-ra mentődik” – the class as one file
				}
			}
		}
		return 'done';
	}

	/** One run of parts → a joined recording (the parts' videos go; their starts stay, for a late piece). @return array|null */
	private static function join_run( $session_id, $role, array $run ) {
		$dir   = OYS_Live::rec_dir();
		$id    = strtolower( wp_generate_password( 12, false, false ) );
		$file  = $id . '-' . strtolower( wp_generate_password( 16, false, false ) ) . '.mp4';
		$files = array_map( fn( $r ) => $dir . '/' . $r['file'], $run );
		if ( function_exists( 'set_time_limit' ) ) {
			@set_time_limit( 0 ); // phpcs:ignore WordPress.PHP.NoSilencedErrors
		}
		wp_raise_memory_limit( 'admin' );
		$res = self::join( $files, $dir . '/' . $file );
		// nothing may be lost: the joined file is as long as its parts together
		$sum = array_sum( array_map( fn( $f ) => self::duration( $f ), $files ) );
		if ( true === $res && self::$seconds + 2 < $sum ) {
			$res = new WP_Error( 'oys_join', sprintf( 'Joined %.1f s of %.1f s.', self::$seconds, $sum ) );
		}
		if ( true !== $res ) {
			if ( is_file( $dir . '/' . $file ) ) {
				wp_delete_file( $dir . '/' . $file );
			}
			oys_log( 'Recording parts could not be joined', array( 'session' => (int) $session_id, 'role' => $role, 'parts' => count( $run ), 'error' => $res->get_error_message() ) );
			return null;
		}
		$wall = array_sum( array_map( fn( $r ) => (int) ( $r['wall'] ?? $r['minutes'] ?? 0 ), $run ) );
		$rec  = array_merge(
			array(
				'id'      => $id,
				'file'    => $file,
				'mime'    => 'video/mp4',
				'role'    => $role,
				'status'  => 'finished',
				'seq'     => 0,
				'bytes'   => (int) filesize( $dir . '/' . $file ),
				'started' => (int) $run[0]['started'],
				'last'    => max( array_map( fn( $r ) => (int) ( $r['last'] ?? 0 ), $run ) ),
				'fast'    => 1,
				'fast_v'  => self::VERSION,
				'codecs'  => (string) ( $run[0]['codecs'] ?? '' ),
				'parts'   => array_map( fn( $r ) => $r['id'], $run ),
			),
			self::length_fields( array( 'wall' => $wall ), self::$seconds )
		);
		$ids = $rec['parts'];
		OYS_Live::with_lock( $session_id, function () use ( $session_id, $rec, $ids ) {
			$recs = OYS_Live::recordings( OYS_Live::row( $session_id ) );
			foreach ( $recs as $i => $r ) {
				if ( in_array( $r['id'], $ids, true ) ) {
					$recs[ $i ]['merged'] = $rec['id'];
					unset( $recs[ $i ]['pub'] );
				}
			}
			$recs[] = $rec;
			OYS_Live::save_recs( $session_id, $recs );
		} );
		foreach ( $run as $r ) {
			OYS_Live::delete_rec_files( $r, true );
		}
		return $rec;
	}
}
