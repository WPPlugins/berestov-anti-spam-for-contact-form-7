<?php

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class BASCF7_Stats {

	public static function default_stats() {
		return array(
			'all'    => array(
				'passed'  => 0,
				'blocked' => 0,
			),
			'events'  => array(
				'passed'  => array(),
				'blocked' => array(),
			),
		);
	}

	public static function get_option_name( $module ) {
		return 'comments' === $module ? BASCF7_Admin::OPTION_STATS_COMMENTS : BASCF7_Admin::OPTION_STATS;
	}

	public static function get_stats( $module ) {
		$stats = get_option( self::get_option_name( $module ), array() );
		if ( ! is_array( $stats ) ) {
			$stats = array();
		}

		$defaults = self::default_stats();
		$stats = wp_parse_args( $stats, $defaults );
		$stats['all'] = wp_parse_args( isset( $stats['all'] ) && is_array( $stats['all'] ) ? $stats['all'] : array(), $defaults['all'] );
		$stats['events'] = wp_parse_args( isset( $stats['events'] ) && is_array( $stats['events'] ) ? $stats['events'] : array(), $defaults['events'] );
		$stats['events']['passed'] = self::sanitize_events( $stats['events']['passed'] );
		$stats['events']['blocked'] = self::sanitize_events( $stats['events']['blocked'] );
		$stats['all']['passed'] = max( 0, absint( $stats['all']['passed'] ) );
		$stats['all']['blocked'] = max( 0, absint( $stats['all']['blocked'] ) );
		return $stats;
	}

	private static function sanitize_events( $events ) {
		$result = array();
		if ( ! is_array( $events ) ) {
			return $result;
		}
		foreach ( $events as $event ) {
			$event = absint( $event );
			if ( $event > 0 ) {
				$result[] = $event;
			}
		}
		sort( $result );
		return $result;
	}

	public static function record( $module, $blocked ) {
		$stats = self::get_stats( $module );
		$key = $blocked ? 'blocked' : 'passed';
		$stats['all'][ $key ] = absint( $stats['all'][ $key ] ) + 1;
		$stats['events'][ $key ][] = time();
		$stats['events'][ $key ] = self::trim_events( $stats['events'][ $key ] );
		update_option( self::get_option_name( $module ), $stats );
	}

	private static function trim_events( $events ) {
		$events = self::sanitize_events( $events );
		$min = time() - ( 35 * DAY_IN_SECONDS );
		$result = array();
		foreach ( $events as $event ) {
			if ( $event >= $min ) {
				$result[] = $event;
			}
		}
		return $result;
	}

	public static function reset( $module ) {
		update_option( self::get_option_name( $module ), self::default_stats() );
	}

	private static function count_since( $events, $seconds ) {
		$cutoff = time() - absint( $seconds );
		$count = 0;
		foreach ( self::sanitize_events( $events ) as $event ) {
			if ( $event >= $cutoff ) {
				$count++;
			}
		}
		return $count;
	}

	public static function get_summary( $module ) {
		$stats = self::get_stats( $module );
		return array(
			'today' => array(
				'passed' => self::count_since( $stats['events']['passed'], DAY_IN_SECONDS ),
				'blocked' => self::count_since( $stats['events']['blocked'], DAY_IN_SECONDS ),
			),
			'7days' => array(
				'passed' => self::count_since( $stats['events']['passed'], 7 * DAY_IN_SECONDS ),
				'blocked' => self::count_since( $stats['events']['blocked'], 7 * DAY_IN_SECONDS ),
			),
			'30days' => array(
				'passed' => self::count_since( $stats['events']['passed'], 30 * DAY_IN_SECONDS ),
				'blocked' => self::count_since( $stats['events']['blocked'], 30 * DAY_IN_SECONDS ),
			),
			'all' => array(
				'passed' => absint( $stats['all']['passed'] ),
				'blocked' => absint( $stats['all']['blocked'] ),
			),
		);
	}
}
