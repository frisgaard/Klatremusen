/* Login med passkey alene */
$(function () {
    'use strict';
    var A = window.klatremusen;
    var $box = $('#passkey-login');
    if (!$box.length) return;
    if (!A.webauthnSupported()) { $box.hide(); return; }
    var $status = $('#passkey-status');
    $('#use-passkey').on('click', function () {
        var $btn = $(this).prop('disabled', true);
        $status.text('Følg anvisningen fra din browser eller sikkerhedsnøgle…');
        A.api('passkey_login_options', {}).then(function (r) {
            return A.webauthnGet(r.publicKey);
        }).then(function (assertion) {
            return A.api('passkey_login', assertion);
        }).done(function (r) {
            location.href = r.next || './';
        }).fail(function (err) {
            $status.text(typeof err === 'string' ? err : A.webauthnError(err));
            $btn.prop('disabled', false);
        });
    });
});

/* Andet login-trin: FIDO2-sikkerhedsnøgle eller backup-kode */
$(function () {
    'use strict';
    var A = window.klatremusen;
    var $box = $('#mfa');
    if (!$box.length) return;
    var next = $box.data('next') || './';
    var $status = $('#key-status');

    function done() { location.href = next; }

    function useKey() {
        if (!A.webauthnSupported()) {
            $status.text('Din browser understøtter ikke sikkerhedsnøgler her (kræver HTTPS). Brug en backup-kode.');
            $('.backup-details').attr('open', true);
            return;
        }
        var $btn = $('#use-key').prop('disabled', true);
        $status.text('Følg anvisningen fra din browser eller sikkerhedsnøgle…');
        A.api('mfa_options', {}).then(function (r) {
            return A.webauthnGet(r.publicKey);
        }).then(function (assertion) {
            return A.api('mfa_verify_key', assertion);
        }).done(done).fail(function (err) {
            $status.text(typeof err === 'string' ? err : A.webauthnError(err));
            $btn.prop('disabled', false);
        });
    }

    $('#use-key').on('click', useKey);

    $('#code-form').on('submit', function (e) {
        e.preventDefault();
        var $btn = $(this).find('button').prop('disabled', true);
        A.api('mfa_verify_code', { code: this.code.value }).done(function (r) {
            if (r.codes_left <= 3) {
                A.confirm('Du har ' + r.codes_left + ' backup-koder tilbage.\n\nLav nye under "Min konto".', 'Fortsæt').always(done);
                return;
            }
            done();
        }).always(function () { $btn.prop('disabled', false); });
    });

    // Start automatisk, så brugeren bare skal røre nøglen
    if (A.webauthnSupported()) useKey(); else $('.backup-details').attr('open', true);
});
