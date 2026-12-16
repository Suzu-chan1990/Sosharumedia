/* Sōsharumedia admin - v1.1 */
( function () {
    'use strict';

    var cfg = window.SosharuAdmin || {};
    var toastTimer = null;

    function toast( message, isError ) {
        var el = document.getElementById( 'ssm-toast' );
        if ( ! el ) return;
        el.textContent = message;
        el.className = 'show' + ( isError ? ' error' : '' );
        window.clearTimeout( toastTimer );
        toastTimer = window.setTimeout( function () { el.className = ''; }, isError ? 7000 : 2600 );
    }

    // Sends one admin-ajax request and always resolves with { ok, message, data }.
    function send( action, fields ) {
        var body = fields instanceof FormData ? fields : new FormData();
        if ( ! ( fields instanceof FormData ) ) {
            Object.keys( fields || {} ).forEach( function ( key ) { body.append( key, fields[ key ] ); } );
        }
        body.append( 'action', action );
        body.append( 'nonce', cfg.nonce );

        return fetch( cfg.ajaxUrl, { method: 'POST', credentials: 'same-origin', body: body } )
            .then( function ( response ) { return response.json(); } )
            .then( function ( json ) {
                var data = ( json && json.data ) || {};
                return { ok: !! ( json && json.success ), message: data.message || '', data: data };
            } )
            .catch( function () {
                return { ok: false, message: cfg.i18n.error, data: {} };
            } );
    }

    function finish( result, resultEl ) {
        var message = result.message || ( result.ok ? cfg.i18n.saved : cfg.i18n.error );
        if ( resultEl ) {
            resultEl.textContent = message;
            resultEl.className = 'ssm-result ' + ( result.ok ? 'ok' : 'fail' );
        } else {
            toast( message, ! result.ok );
        }
        if ( result.ok && result.data.reload ) {
            if ( resultEl ) toast( message, false );
            window.setTimeout( function () { window.location.reload(); }, 900 );
        }
    }

    // Switches save instantly.
    document.addEventListener( 'change', function ( event ) {
        var input = event.target;
        if ( ! input.matches || ! input.matches( 'input[data-ssm-toggle]' ) ) return;

        input.disabled = true;
        send( 'sosharu_toggle', { key: input.getAttribute( 'data-ssm-toggle' ), val: input.checked ? '1' : '0' } ).then( function ( result ) {
            input.disabled = false;
            if ( ! result.ok ) input.checked = ! input.checked;
            finish( result, null );
        } );
    } );

    // Forms.
    document.addEventListener( 'submit', function ( event ) {
        var form = event.target;
        if ( ! form.matches || ! form.matches( 'form.ssm-form' ) ) return;
        event.preventDefault();

        var button = form.querySelector( 'button[type="submit"]' );
        var label = button ? button.textContent : '';
        var resultId = form.getAttribute( 'data-ssm-result' );
        var resultEl = resultId ? document.getElementById( resultId ) : null;
        var body = new FormData( form );
        body.append( 'section', form.getAttribute( 'data-ssm-section' ) );

        if ( button ) { button.disabled = true; button.textContent = cfg.i18n.working; }
        if ( resultEl ) { resultEl.textContent = ''; resultEl.className = 'ssm-result'; }

        send( 'sosharu_save', body ).then( function ( result ) {
            if ( button ) { button.disabled = false; button.textContent = label; }
            if ( result.ok ) {
                // Never leave secrets in the page after saving.
                form.querySelectorAll( 'input[type="password"]' ).forEach( function ( field ) { field.value = ''; } );
            }
            finish( result, resultEl );
        } );
    } );

    // Buttons.
    document.addEventListener( 'click', function ( event ) {
        var copy = event.target.closest ? event.target.closest( '[data-ssm-copy]' ) : null;
        if ( copy ) {
            var text = copy.getAttribute( 'data-ssm-copy' );
            if ( navigator.clipboard && navigator.clipboard.writeText ) {
                navigator.clipboard.writeText( text ).then( function () { toast( cfg.i18n.copied, false ); } );
            } else {
                var helper = document.createElement( 'textarea' );
                helper.value = text;
                document.body.appendChild( helper );
                helper.select();
                try { document.execCommand( 'copy' ); toast( cfg.i18n.copied, false ); } catch ( e ) {}
                document.body.removeChild( helper );
            }
            return;
        }

        var button = event.target.closest ? event.target.closest( '[data-ssm-do]' ) : null;
        if ( ! button ) return;
        event.preventDefault();

        var question = button.getAttribute( 'data-ssm-confirm' );
        if ( question && ! window.confirm( question ) ) return;

        var resultId = button.getAttribute( 'data-ssm-result' );
        var resultEl = resultId ? document.getElementById( resultId ) : null;
        var label = button.textContent;
        var fields = { 'do': button.getAttribute( 'data-ssm-do' ) };
        if ( button.hasAttribute( 'data-ssm-arg' ) ) fields.arg = button.getAttribute( 'data-ssm-arg' );

        button.disabled = true;
        button.textContent = cfg.i18n.working;
        if ( resultEl ) { resultEl.textContent = ''; resultEl.className = 'ssm-result'; }

        send( 'sosharu_action', fields ).then( function ( result ) {
            button.disabled = false;
            button.textContent = label;
            finish( result, resultEl );
        } );
    } );
}() );
