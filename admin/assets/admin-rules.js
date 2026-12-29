/**
 * DiscountWise admin: drag-to-reorder priorities, delete confirm,
 * conditional rule-form sections per type, quantity tier repeater.
 */
( function ( $ ) {
	'use strict';

	$( function () {
		/* ---- Discounts list: drag cards to reorder priority ---- */
		var $list = $( '#dw-card-list' );

		if ( $list.length && $list.find( '.dw-card[data-rule-id]' ).length > 1 ) {
			$list.sortable( {
				handle: '.dw-drag',
				items: '.dw-card',
				axis: 'y',
				cursor: 'grabbing',
				placeholder: 'dw-card-placeholder',
				forcePlaceholderSize: true,
				update: function () {
					var order = $list.find( '.dw-card[data-rule-id]' ).map( function () {
						return $( this ).data( 'rule-id' );
					} ).get();

					$.post( discountwiseAdmin.ajaxUrl, {
						action: 'discountwise_save_priorities',
						nonce: discountwiseAdmin.priorityNonce,
						order: order
					} ).done( function ( res ) {
						if ( ! res || ! res.success ) {
							window.alert( discountwiseAdmin.priorityError );
						}
					} ).fail( function () {
						window.alert( discountwiseAdmin.priorityError );
					} );
				}
			} );
		}

		/* ---- Smooth on/off toggle (no page reload) ---- */
		$( document ).on( 'click', '.dw-toggle', function () {
			var $t = $( this );
			if ( $t.hasClass( 'dw-busy' ) ) {
				return;
			}
			$t.addClass( 'dw-busy' );

			$.post( discountwiseAdmin.ajaxUrl, {
				action: 'discountwise_toggle_rule',
				rule: $t.data( 'rule-id' ),
				nonce: $t.data( 'nonce' )
			} ).done( function ( res ) {
				if ( res && res.success ) {
					var on = 'enabled' === res.data.status;
					$t.toggleClass( 'is-on', on ).attr( 'aria-pressed', on ? 'true' : 'false' );
					$t.closest( '.dw-card' ).toggleClass( 'is-off', ! on );
				} else {
					window.alert( discountwiseAdmin.toggleError );
				}
			} ).fail( function () {
				window.alert( discountwiseAdmin.toggleError );
			} ).always( function () {
				$t.removeClass( 'dw-busy' );
			} );
		} );

		/* ---- Close any open card menu when clicking elsewhere ---- */
		$( document ).on( 'click', function ( e ) {
			$( 'details.dw-menu[open]' ).each( function () {
				if ( ! $.contains( this, e.target ) ) {
					this.removeAttribute( 'open' );
				}
			} );
		} );

		/* ---- Delete confirmation ---- */
		$( document ).on( 'click', '.dw-delete-rule', function ( e ) {
			if ( ! window.confirm( discountwiseAdmin.confirmDelete ) ) {
				e.preventDefault();
			}
		} );

		/* ---- Rule form: sections shown per type ---- */
		var $type = $( '#dw_type' );

		// type => which rows are visible + amount label/suffix.
		var typeConfig = {
			percentage: { rows: [ 'amount', 'scope' ], label: discountwiseAdmin.i18nAmount, suffix: '%' },
			fixed: { rows: [ 'amount', 'scope' ], label: discountwiseAdmin.i18nAmount, suffix: discountwiseAdmin.currencySymbol },
			fixed_price: { rows: [ 'amount', 'scope' ], label: discountwiseAdmin.i18nNewPrice, suffix: discountwiseAdmin.currencySymbol },
			quantity_tiers: { rows: [ 'tiers', 'scope' ] },
			cart_discount: { rows: [ 'amount', 'cart' ], label: discountwiseAdmin.i18nDiscountAmount },
			bogo: { rows: [ 'bogo', 'scope' ] }
		};

		function cartSuffix() {
			return $( '#dw_cart_discount_type' ).val() === 'percentage' ? '%' : discountwiseAdmin.currencySymbol;
		}

		function toggleScopeRows() {
			var scope = $( '#dw_scope' ).val(),
				scopeVisible = $( '.dw-row-scope' ).is( ':visible' );
			$( '.dw-scope-products' ).toggle( scopeVisible && scope === 'products' );
			$( '.dw-scope-categories' ).toggle( scopeVisible && scope === 'categories' );
		}

		function applyType() {
			if ( ! $type.length ) {
				return;
			}
			var cfg = typeConfig[ $type.val() ] || typeConfig.percentage;

			$.each( [ 'amount', 'cart', 'tiers', 'bogo', 'scope' ], function ( i, row ) {
				$( '.dw-row-' + row ).toggle( cfg.rows.indexOf( row ) !== -1 );
			} );

			if ( cfg.label ) {
				$( '#dw-amount-label' ).text( cfg.label );
			}
			$( '#dw-amount-suffix' ).text(
				$type.val() === 'cart_discount' ? cartSuffix() : ( cfg.suffix || '' )
			);

			toggleScopeRows();
		}

		if ( $type.length ) {
			$type.on( 'change', applyType );
			$( '#dw_scope' ).on( 'change', toggleScopeRows );
			$( '#dw_cart_discount_type' ).on( 'change', function () {
				$( '#dw-amount-suffix' ).text( cartSuffix() );
			} );
			applyType();
		}

		/* ---- Quantity tiers: a discount or a price per unit ---- */
		$( '#dw_tier_type' ).on( 'change', function () {
			var isPrice = $( this ).val() === 'price';
			$( '.dw-tier-off' ).toggle( ! isPrice );
			$( '.dw-tier-price' ).toggle( isPrice );
		} );

		/* ---- Quantity tier repeater ---- */
		$( '#dw-add-tier' ).on( 'click', function () {
			var $tbody = $( '#dw-tiers-table tbody' ),
				$row = $tbody.find( '.dw-tier-row' ).first().clone();
			$row.find( 'input' ).val( '' );
			$tbody.append( $row );
		} );

		$( document ).on( 'click', '.dw-remove-tier', function () {
			var $rows = $( '#dw-tiers-table .dw-tier-row' );
			if ( $rows.length > 1 ) {
				$( this ).closest( '.dw-tier-row' ).remove();
			} else {
				$rows.find( 'input' ).val( '' );
			}
		} );
	} );
} )( jQuery );
