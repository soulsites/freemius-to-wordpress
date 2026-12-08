/**
 * wordpress.org-Seite: Version zum Deploy übernehmen, Bestätigungen,
 * Doppel-Submits während langer SVN-Vorgänge verhindern.
 */
( function ( jQuery ) {
	'use strict';

	class FsdWporg {
		/**
		 * @param {Object} config Lokalisierte Daten (fsdWporg).
		 */
		constructor( config ) {
			this.i18n    = config.i18n || {};
			this.$deploy = jQuery( '#fsd-wporg-deploy' );
			this.$assets = jQuery( '#fsd-wporg-assets' );
		}

		init() {
			this.$deploy.on( 'submit', ( e ) => this.confirmDeploy( e ) );
			this.$assets.on( 'submit', ( e ) => this.confirmAssets( e ) );
			jQuery( '.fsd-wporg-form' ).on( 'submit', ( e ) => this.lock( e ) );
		}

		confirmDeploy( e ) {
			const version = this.$deploy.find( 'select[name="tag_id"] option:selected' ).data( 'version' );

			if ( ! window.confirm( this.i18n.confirmDeploy.replace( '%s', version ) ) ) {
				e.preventDefault();
				e.stopImmediatePropagation();
			}
		}

		confirmAssets( e ) {
			if ( this.$assets.find( '.fsd-wporg-delete:checked' ).length && ! window.confirm( this.i18n.confirmDelete ) ) {
				e.preventDefault();
				e.stopImmediatePropagation();
			}
		}

		lock( e ) {
			if ( e.isDefaultPrevented() ) {
				return;
			}
			jQuery( '.fsd-wporg-form button[type="submit"]' ).prop( 'disabled', true );
			jQuery( e.currentTarget ).find( 'button[type="submit"]' ).text( this.i18n.working );
		}
	}

	jQuery( function () {
		if ( window.fsdWporg ) {
			new FsdWporg( window.fsdWporg ).init();
		}
	} );
}( jQuery ) );
