/*!
 * Tests for ext.translate.statsbar.
 *
 * @license GPL-2.0-or-later
 */

( function () {
	'use strict';

	QUnit.module( 'ext.translate.statsbar', QUnit.newMwEnvironment( {
		beforeEach: function () {
			const stats = [ {
				group: 'page-Example',
				total: 4,
				translated: 2,
				proofread: 1,
				fuzzy: 0
			} ];
			this.loadStats = this.sandbox.stub( mw.translate, 'loadMessageGroupStatsForItem' )
				.callsFake( ( language ) => {
					mw.translate.languagestats[ language ] = stats;
					return $.Deferred().resolve().promise();
				} );
		},
		afterEach: function () {
			delete mw.translate.languagestats.nl;
		}
	} ) );

	QUnit.test( 'Statsbar is shown for a regular group', function ( assert ) {
		const $container = $( '<div>' ).languagestatsbar( {
			language: 'nl',
			group: 'page-Example',
			onlyLoadCurrentGroupData: true
		} );

		assert.true( this.loadStats.calledOnceWith( 'nl', 'page-Example' ), 'Statistics are loaded' );
		assert.strictEqual( $container.find( '.tux-statsbar' ).length, 1, 'Statsbar is rendered' );
		assert.strictEqual(
			$container.find( '.tux-statsbar-info' ).text(),
			'(translate-statsbar-tooltip: 50, 25)',
			'Statsbar shows the group progress'
		);
	} );

	QUnit.test( 'Statsbar is not shown for dynamic groups', function ( assert ) {
		[ '!recent', '!additions' ].forEach( ( group ) => {
			const $container = $( '<div>' ).languagestatsbar( {
				language: 'nl',
				group: group,
				onlyLoadCurrentGroupData: true
			} );

			assert.strictEqual( $container.children().length, 0, 'No statsbar for ' + group );
		} );
		assert.true( this.loadStats.notCalled, 'Statistics are not requested for dynamic groups' );
	} );

	QUnit.test( 'A statsbar replaced while loading does not add a second bar', function ( assert ) {
		const pending = [];
		this.loadStats.callsFake( () => {
			const deferred = $.Deferred();
			pending.push( deferred );
			return deferred.promise();
		} );
		const options = {
			language: 'nl',
			group: 'page-Example',
			onlyLoadCurrentGroupData: true
		};

		// The message table resets its statsbar like this when the filter
		// changes, which can happen before the first one has loaded.
		const $container = $( '<div>' ).languagestatsbar( options );
		$container.empty().removeData().languagestatsbar( options );

		mw.translate.languagestats.nl = [ {
			group: 'page-Example',
			total: 4,
			translated: 2,
			proofread: 1,
			fuzzy: 0
		} ];
		pending.forEach( ( deferred ) => deferred.resolve() );

		assert.strictEqual( pending.length, 2, 'Statistics are requested by both statsbars' );
		assert.strictEqual( $container.find( '.tux-statsbar' ).length, 1, 'Only one statsbar is rendered' );
	} );
}() );
