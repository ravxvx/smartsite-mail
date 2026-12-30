<?php
/**
 * Find Businesses: Google Maps results through SerpApi (engine=google_maps),
 * using the SerpApi key saved for the Google events import (Awenly Directory).
 * 1 SerpApi search = up to 20 places; up to 3 pages (60) per category.
 * Searches are added to the same monthly counter as the events import.
 */
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

function ssm_serp_key() {
	if ( function_exists( 'awd_gi_get' ) ) {
		$o = awd_gi_get();
		return (string) ( $o['key'] ?? '' );
	}
	return '';
}

function ssm_business_search_serp( $category, $location, $max = 60, $opts = array() ) {
	$opts = wp_parse_args( (array) $opts, array( 'find_emails' => true, 'deadline' => 0, 'skip_duplicates' => true ) );
	$key  = ssm_serp_key();
	if ( ! $key ) {
		return new WP_Error( 'ssm_serp_key', 'No SerpApi key saved. Add it under Events → Google events import.' );
	}
	$max    = max( 1, min( 60, (int) $max ) );
	$places = array();
	for ( $start = 0; $start < 60 && count( $places ) < $max; $start += 20 ) {
		$args = array( 'engine' => 'google_maps', 'type' => 'search', 'q' => $category . ' in ' . $location, 'hl' => 'en', 'start' => $start, 'api_key' => $key );
		$res  = wp_remote_get( add_query_arg( array_map( 'rawurlencode', $args ), 'https://serpapi.com/search.json' ), array( 'timeout' => 45 ) );
		if ( function_exists( 'awd_gi_count' ) ) {
			awd_gi_count( 1 );
		}
		if ( is_wp_error( $res ) ) {
			if ( $places ) {
				break;
			}
			return $res;
		}
		$data = json_decode( wp_remote_retrieve_body( $res ), true );
		if ( ! empty( $data['error'] ) ) {
			if ( $places || false !== stripos( $data['error'], "hasn't returned any results" ) ) {
				break;
			}
			return new WP_Error( 'ssm_serp_api', 'SerpApi: ' . $data['error'] );
		}
		$batch = (array) ( $data['local_results'] ?? array() );
		if ( ! $batch && ! empty( $data['place_results'] ) ) {
			$batch = array( $data['place_results'] );
		}
		$places = array_merge( $places, $batch );
		if ( count( $batch ) < 20 || empty( $data['serpapi_pagination']['next'] ) ) {
			break;
		}
	}
	$items = array();
	foreach ( array_slice( $places, 0, $max ) as $p ) {
		$name = sanitize_text_field( $p['title'] ?? '' );
		if ( ! $name || ! empty( $p['permanently_closed'] ) || false !== stripos( (string) ( $p['open_state'] ?? '' ), 'permanently closed' ) || false !== stripos( (string) ( $p['open_state'] ?? '' ), 'temporarily closed' ) ) {
			continue;
		}
		$site     = esc_url_raw( $p['website'] ?? '' );
		$loc      = sanitize_text_field( $p['address'] ?? $location );
		$place_id = sanitize_text_field( $p['place_id'] ?? ( $p['data_id'] ?? '' ) );
		$dup      = $opts['skip_duplicates'] && ( ssm_business_is_duplicate( $name, $site, $place_id ) || ( function_exists( 'ssm_osm_similar_listing' ) && ssm_osm_similar_listing( $name ) ) );
		$late     = ! $dup && $site && $opts['find_emails'] && $opts['deadline'] && time() >= $opts['deadline'];
		$found    = ( $site && $opts['find_emails'] && ! $dup && ! $late ) ? ssm_business_find_email( $site, $opts['deadline'] ? $opts['deadline'] + 8 : 0, $name ) : array( 'email' => '', 'kind' => '', 'source' => '', 'all' => array(), 'description' => '' );
		$items[]  = array(
			'duplicate'   => $dup,
			'not_checked' => $late,
			'place_id'    => $place_id,
			'name'        => $name,
			'location'    => $loc,
			'website'     => $site,
			'lat'         => isset( $p['gps_coordinates']['latitude'] ) ? round( (float) $p['gps_coordinates']['latitude'], 4 ) : '',
			'lng'         => isset( $p['gps_coordinates']['longitude'] ) ? round( (float) $p['gps_coordinates']['longitude'], 4 ) : '',
			'email'       => $found['email'],
			'kind'        => $found['kind'],
			'source'      => $found['source'],
			'all'         => $found['all'],
			'description' => $found['description'],
			'socials'     => $found['socials'] ?? array(),
			'phone'       => ! empty( $found['phone'] ) ? $found['phone'] : sanitize_text_field( (string) ( $p['phone'] ?? '' ) ),
			'no_send'     => ( $found['email'] && 'personal' === $found['kind'] && ssm_business_is_consent_country( $loc . ' ' . $location ) ),
		);
	}
	return $items;
}
