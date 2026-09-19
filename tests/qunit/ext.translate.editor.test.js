/*!
 * Tests for ext.translate.editor.
 *
 * @license GPL-2.0-or-later
 */

( function () {
	'use strict';

	QUnit.module( 'ext.translate.editor', QUnit.newMwEnvironment( {
		beforeEach: function () {
			const $trigger = $( '<div>' ).addClass( 'tux-message' ).appendTo( '#qunit-fixture' );
			this.editor = Object.create( mw.translate.editor );
			this.editor.message = { group: 'test-group', title: 'MediaWiki:Test/fi' };
			this.editor.$editTrigger = $trigger;
			this.editor.$messageItem = $( '<div>' ).addClass( 'message' ).appendTo( $trigger );
			this.editor.$editor = $( '<div>' )
				.addClass( 'tux-message-editor hide' )
				.append(
					$( '<div>' ).addClass( 'editcolumn seven' ).append(
						$( '<textarea>' ),
						$( '<button>' ).addClass( 'tux-editor-save-button' )
					),
					$( '<div>' ).addClass( 'infocolumn-block five' ).append(
						$( '<div>' ).addClass( 'message-desc-viewer' ),
						$( '<div>' ).addClass( 'message-desc-editor hide' ).append(
							$( '<textarea>' ).addClass( 'tux-textarea-documentation' ),
							$( '<button>' ).addClass( 'tux-editor-savedoc-button' )
						)
					)
				)
				.appendTo( $trigger );
			this.sandbox.stub( this.editor, 'resizeInsertables' );
			this.sandbox.stub( this.editor, 'logTranslationSuggestion' );
		}
	} ) );

	function getSaveAccessKeyOwners( $editor ) {
		return $editor.find( '[accesskey="s"]' ).get().map( ( element ) => element.className );
	}

	QUnit.test( 'Save access key follows the documentation editor', function ( assert ) {
		const editor = this.editor;

		editor.show();
		assert.deepEqual( getSaveAccessKeyOwners( editor.$editor ), [ 'tux-editor-save-button' ],
			'Translation is saved when the documentation editor is closed' );

		editor.showDocumentationEditor();
		assert.deepEqual( getSaveAccessKeyOwners( editor.$editor ), [ 'tux-editor-savedoc-button' ],
			'Documentation is saved while the documentation editor is open' );

		editor.hideDocumentationEditor();
		assert.deepEqual( getSaveAccessKeyOwners( editor.$editor ), [ 'tux-editor-save-button' ],
			'Translation is saved again after closing the documentation editor' );
	} );

	QUnit.test( 'Save access key when the editor is hidden and shown again', function ( assert ) {
		const editor = this.editor;

		editor.show();
		editor.showDocumentationEditor();
		editor.hide();
		assert.deepEqual( getSaveAccessKeyOwners( editor.$editor ), [],
			'No access keys are left on a hidden editor' );

		editor.show();
		assert.deepEqual( getSaveAccessKeyOwners( editor.$editor ), [ 'tux-editor-savedoc-button' ],
			'Documentation is saved when the editor is reopened with the documentation editor open' );

		// Documentation is saved asynchronously, the editor may be hidden by the time it is done
		editor.hide();
		editor.hideDocumentationEditor();
		assert.deepEqual( getSaveAccessKeyOwners( editor.$editor ), [],
			'Closing the documentation editor does not add access keys to a hidden editor' );
	} );

	QUnit.test( 'Advisory warnings allow confirming an outdated translation', function ( assert ) {
		const editor = this.editor;
		editor.message.properties = { status: 'fuzzy' };
		editor.dirty = false;
		editor.$editor.append( $( '<div>' ).addClass( 'tux-notice' ) );
		editor.addNotice( 'Outdated translation', 'fuzzy' );
		const $saveButton = editor.$editor.find( '.tux-editor-save-button' );
		editor.makeSaveButtonContextSensitive( $saveButton );
		const post = this.sandbox.stub( mw.Api.prototype, 'post' );

		for ( const blocksConfirmation of [ false, true ] ) {
			const response = $.Deferred();
			post.returns( response.promise() );
			editor.validateTranslation();
			response.resolve( { validation: { errors: [], warnings: [ 'Validation warning' ], blocksConfirmation } } );
			assert.strictEqual( $saveButton.prop( 'disabled' ), blocksConfirmation );
			assert.strictEqual( editor.$editor.find( '.tux-notice-message.warning' ).text(), 'Validation warning' );
			assert.strictEqual( editor.$editor.find( '.tux-notice-message.fuzzy' ).length, blocksConfirmation ? 0 : 1 );
		}
	} );
}() );
