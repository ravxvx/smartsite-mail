<?php
/**
 * Find Businesses: OpenStreetMap source (free, no API key).
 *
 * Location → Nominatim (one request, cached 30 days) → Overpass query for
 * matching businesses → same item shape as ssm_business_search_google(), so
 * import, duplicates, email checks and consent rules work unchanged.
 * Data © OpenStreetMap contributors, ODbL: listings get an attribution line.
 */
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

function ssm_osm_ua() {
	return 'AwenlyCircleDirectory/1.0 (+' . home_url( '/' ) . '; ' . get_option( 'admin_email' ) . ')';
}

/** Area or bounding box for a place name. */
function ssm_osm_geocode( $location ) {
	$key = 'ssm_osm_geo_' . md5( strtolower( trim( $location ) ) );
	$hit = get_transient( $key );
	if ( is_array( $hit ) ) {
		return $hit;
	}
	$res = wp_remote_get( add_query_arg( array( 'format' => 'jsonv2', 'limit' => 1, 'q' => $location ), 'https://nominatim.openstreetmap.org/search' ), array(
		'timeout' => 20,
		'headers' => array( 'User-Agent' => ssm_osm_ua(), 'Accept-Language' => 'en' ),
	) );
	if ( is_wp_error( $res ) ) {
		return $res;
	}
	$data = json_decode( wp_remote_retrieve_body( $res ), true );
	if ( empty( $data[0]['boundingbox'] ) ) {
		return new WP_Error( 'ssm_osm_geo', 'OpenStreetMap could not find the location "' . $location . '". Try "Town, Country".' );
	}
	$p   = $data[0];
	$out = array(
		'bbox'    => array_map( 'floatval', $p['boundingbox'] ), // south, north, west, east
		'area'    => 0,
		'country' => trim( (string) substr( strrchr( ',' . (string) ( $p['display_name'] ?? $location ), ',' ), 1 ) ),
	);
	if ( 'relation' === ( $p['osm_type'] ?? '' ) ) {
		$out['area'] = 3600000000 + (int) $p['osm_id'];
	} elseif ( 'way' === ( $p['osm_type'] ?? '' ) ) {
		$out['area'] = 2400000000 + (int) $p['osm_id'];
	}
	set_transient( $key, $out, 30 * DAY_IN_SECONDS );
	return $out;
}

/** Keywords and extra tag filters for a category such as "Yoga studio". */
function ssm_osm_category_filters( $category ) {
	$stop  = array( 'studio', 'studios', 'centre', 'centres', 'center', 'centers', 'clinic', 'clinics', 'therapy', 'therapies', 'therapist', 'therapists', 'practitioner', 'practitioners', 'services', 'service', 'the', 'and', 'in', 'of', 'for', 'class', 'classes', 'teacher', 'teachers', 'school', 'shop', 'healing' );
	$words = array_values( array_filter( preg_split( '/[^a-z]+/', strtolower( remove_accents( $category ) ) ), function ( $w ) use ( $stop ) {
		return strlen( $w ) > 2 && ! in_array( $w, $stop, true );
	} ) );
	if ( ! $words ) {
		$words = array_values( array_filter( preg_split( '/[^a-z]+/', strtolower( remove_accents( $category ) ) ) ) );
	}
	$tags = array();
	$spec = array( 'massage', 'acupuncture', 'reflexology', 'reiki', 'hypnotherapy', 'homeopathy', 'osteopathy', 'chiropractic', 'naturopathy', 'ayurveda', 'herbalism', 'aromatherapy', 'kinesiology', 'shiatsu' );
	foreach ( $words as $w ) {
		if ( in_array( $w, array( 'yoga', 'pilates' ), true ) ) {
			$tags[] = '["sport"~"' . $w . '",i]';
		}
		if ( in_array( $w, $spec, true ) ) {
			$tags[] = '["healthcare:speciality"~"' . $w . '",i]';
		}
		if ( 'massage' === $w ) {
			$tags[] = '["shop"="massage"]';
		}
		if ( in_array( $w, array( 'spa', 'spas' ), true ) ) {
			$tags[] = '["leisure"="spa"]';
			$tags[] = '["amenity"="spa"]';
		}
		if ( in_array( $w, array( 'sauna', 'float', 'floating' ), true ) ) {
			$tags[] = '["leisure"="sauna"]';
		}
		if ( in_array( $w, array( 'holistic', 'wellness', 'wellbeing', 'alternative', 'complementary' ), true ) ) {
			$tags[] = '["healthcare"="alternative"]';
		}
		if ( in_array( $w, array( 'counselling', 'counseling', 'psychotherapy', 'psychotherapist', 'counsellor' ), true ) ) {
			$tags[] = '["healthcare"="psychotherapist"]';
			$tags[] = '["healthcare"="counselling"]';
		}
		if ( in_array( $w, array( 'meditation', 'buddhist', 'mindfulness' ), true ) ) {
			$tags[] = '["religion"="buddhist"]["amenity"="place_of_worship"]';
		}
	}
	return array( 'regex' => implode( '|', array_map( 'preg_quote', $words ) ), 'tags' => array_unique( $tags ) );
}

/** Raw Overpass elements for one category in one place. */
function ssm_osm_query( $category, $geo ) {
	$f = ssm_osm_category_filters( $category );
	if ( '' === $f['regex'] ) {
		return array();
	}
	$scope   = $geo['area'] ? '(area.a)' : sprintf( '(%F,%F,%F,%F)', $geo['bbox'][0], $geo['bbox'][2], $geo['bbox'][1], $geo['bbox'][3] );
	$clauses = array( '["name"~"' . $f['regex'] . '",i]', '["healthcare:speciality"~"' . $f['regex'] . '",i]' );
	$clauses = array_merge( $clauses, $f['tags'] );
	$q       = '[out:json][timeout:90];' . ( $geo['area'] ? 'area(' . (int) $geo['area'] . ')->.a;' : '' ) . '(';
	foreach ( $clauses as $c ) {
		$q .= 'nwr' . $scope . $c . '["name"];';
	}
	$q .= ');out center tags 600;';
	$res = wp_remote_post( 'https://overpass-api.de/api/interpreter', array(
		'timeout' => 100,
		'headers' => array( 'User-Agent' => ssm_osm_ua() ),
		'body'    => array( 'data' => $q ),
	) );
	if ( is_wp_error( $res ) ) {
		return $res;
	}
	$code = (int) wp_remote_retrieve_response_code( $res );
	if ( 200 !== $code ) {
		return new WP_Error( 'ssm_osm_api', 429 === $code || 504 === $code ? 'OpenStreetMap (Overpass) is busy right now. Please try again in a minute, or use a smaller location (a town instead of a whole country).' : 'OpenStreetMap search failed (HTTP ' . $code . ').' );
	}
	$data = json_decode( wp_remote_retrieve_body( $res ), true );
	return (array) ( $data['elements'] ?? array() );
}

function ssm_osm_free_mail( $domain ) {
	return (bool) preg_match( '/^(gmail|googlemail|hotmail|outlook|live|yahoo|icloud|me|mac|aol|eircom|protonmail|proton|gmx|msn|btinternet|sky|virginmedia|ymail)\./i', $domain );
}

/**
 * Same contract as ssm_business_search_google(): $opts find_emails, deadline, skip_duplicates.
 */
function ssm_business_search_osm( $category, $location, $max = 60, $opts = array() ) {
	$opts = wp_parse_args( (array) $opts, array( 'find_emails' => true, 'deadline' => 0, 'skip_duplicates' => true ) );
	$geo  = ssm_osm_geocode( $location );
	if ( is_wp_error( $geo ) ) {
		return $geo;
	}
	$els = ssm_osm_query( $category, $geo );
	if ( is_wp_error( $els ) ) {
		return $els;
	}
	$items = array();
	$seen  = array();
	foreach ( $els as $el ) {
		if ( count( $items ) >= $max ) {
			break;
		}
		$t    = (array) ( $el['tags'] ?? array() );
		$name = sanitize_text_field( $t['name'] ?? '' );
		if ( ! $name || isset( $seen[ strtolower( $name ) ] ) ) {
			continue;
		}
		// Closed, disused or planned places are skipped.
		if ( preg_grep( '/^(disused|abandoned|was|demolished|razed|planned|proposed):/', array_keys( $t ) ) || 'vacant' === ( $t['shop'] ?? '' ) || ! empty( $t['end_date'] ) ) {
			continue;
		}
		// Parks, pitches and other open spaces are not businesses.
		if ( preg_match( '/^(park|pitch|playground|track|stadium|garden|nature_reserve|common|recreation_ground)$/', (string) ( $t['leisure'] ?? '' ) ) || ! empty( $t['highway'] ) || ! empty( $t['landuse'] ) || ! empty( $t['natural'] ) || 'school' === ( $t['amenity'] ?? '' ) ) {
			continue;
		}
		$seen[ strtolower( $name ) ] = true;
		$site = esc_url_raw( $t['website'] ?? ( $t['contact:website'] ?? ( $t['url'] ?? '' ) ) );
		if ( $site && ! preg_match( '#^https?://#i', $site ) ) {
			$site = esc_url_raw( 'https://' . ltrim( $site, '/' ) );
		}
		$town     = $t['addr:city'] ?? ( $t['addr:town'] ?? ( $t['addr:village'] ?? ( $t['addr:suburb'] ?? '' ) ) );
		$loc      = sanitize_text_field( implode( ', ', array_filter( array( $town ? $town : $location, $town ? $geo['country'] : '' ) ) ) );
		$place_id = 'osm:' . ( $el['type'] ?? 'node' ) . '/' . (int) ( $el['id'] ?? 0 );
		$lat      = $el['lat'] ?? ( $el['center']['lat'] ?? '' );
		$lng      = $el['lon'] ?? ( $el['center']['lon'] ?? '' );

		$duplicate   = $opts['skip_duplicates'] && ( ssm_business_is_duplicate( $name, $site, $place_id ) || ssm_osm_similar_listing( $name ) );
		$not_checked = ! $duplicate && $site && $opts['find_emails'] && $opts['deadline'] && time() >= $opts['deadline'];
		$found       = array( 'email' => '', 'kind' => '', 'source' => '', 'all' => array(), 'description' => '' );
		if ( $site && $opts['find_emails'] && ! $duplicate && ! $not_checked ) {
			$found = ssm_business_find_email( $site, $opts['deadline'] ? $opts['deadline'] + 8 : 0, $name );
		}
		$osm_mail = sanitize_email( $t['email'] ?? ( $t['contact:email'] ?? '' ) );
		if ( ! $found['email'] && $osm_mail && ! $duplicate ) {
			list( $local, $domain ) = array_pad( explode( '@', strtolower( $osm_mail ), 2 ), 2, '' );
			$found = array(
				'email'       => $osm_mail,
				'kind'        => ( ssm_business_is_generic_local( $local ) && ! ssm_osm_free_mail( $domain ) ) ? 'generic' : 'personal',
				'source'      => 'https://www.openstreetmap.org/' . ( $el['type'] ?? 'node' ) . '/' . (int) ( $el['id'] ?? 0 ),
				'all'         => array( $osm_mail ),
				'description' => $found['description'],
			);
		}
		$items[] = array(
			'duplicate'   => $duplicate,
			'not_checked' => $not_checked,
			'place_id'    => $place_id,
			'name'        => $name,
			'location'    => $loc,
			'website'     => $site,
			'lat'         => '' !== $lat ? round( (float) $lat, 4 ) : '',
			'lng'         => '' !== $lng ? round( (float) $lng, 4 ) : '',
			'email'       => $found['email'],
			'kind'        => $found['kind'],
			'source'      => $found['source'],
			'all'         => $found['all'],
			'description' => $found['description'],
			'no_send'     => ( $found['email'] && 'personal' === $found['kind'] && ssm_business_is_consent_country( $loc . ' ' . $location ) ),
			'osm'         => true,
			'hours'       => sanitize_text_field( substr( (string) ( $t['opening_hours'] ?? '' ), 0, 80 ) ),
			'phone'       => ! empty( $found['phone'] ) ? $found['phone'] : sanitize_text_field( (string) ( $t['phone'] ?? ( $t['contact:phone'] ?? '' ) ) ),
			'wheelchair'  => in_array( $t['wheelchair'] ?? '', array( 'yes', 'limited' ), true ) ? $t['wheelchair'] : '',
			'socials'     => array_filter( ( $found['socials'] ?? array() ) + array(
				'facebook'  => ssm_osm_social( $t, 'facebook', 'https://www.facebook.com/' ),
				'instagram' => ssm_osm_social( $t, 'instagram', 'https://www.instagram.com/' ),
				'linkedin'  => ssm_osm_social( $t, 'linkedin', '' ),
				'youtube'   => ssm_osm_social( $t, 'youtube', '' ),
				'tiktok'    => ssm_osm_social( $t, 'tiktok', 'https://www.tiktok.com/@' ),
			) ),
		);
	}
	return $items;
}

/** A listing whose title starts with the same name (e.g. "Back 2 Basics Yoga" vs "Back 2 Basics Yoga & Fitness Studio"). */
function ssm_osm_similar_listing( $name ) {
	global $wpdb;
	if ( strlen( $name ) < 6 ) {
		return false;
	}
	return (bool) $wpdb->get_var( $wpdb->prepare( "SELECT ID FROM {$wpdb->posts} WHERE post_type = %s AND post_status <> 'trash' AND post_title LIKE %s LIMIT 1", ssm_claim_post_type(), $wpdb->esc_like( $name ) . '%' ) );
}

function ssm_osm_social( $t, $net, $prefix ) {
	$v = trim( (string) ( $t[ 'contact:' . $net ] ?? ( $t[ $net ] ?? '' ) ) );
	if ( '' === $v ) {
		return '';
	}
	if ( ! preg_match( '#^https?://#i', $v ) ) {
		if ( ! $prefix ) {
			return '';
		}
		$v = $prefix . ltrim( $v, '@/' );
	}
	return esc_url_raw( $v );
}
