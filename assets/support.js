/* Bekræft en support-adgang med den globale administrators passkey */
$(function () {
    'use strict';
    var A = window.klatremusen;
    var $box = $('#support-login'), token = $box.data('token');
    $box.on('click', '.support-verify', function () {
        if (!A.webauthnSupported()) { A.toast('Browseren understøtter ikke passkeys.', 'error'); return; }
        var $btn = $(this).prop('disabled', true);
        A.api('options', { token: token }).then(function (r) {
            return A.webauthnGet(r.publicKey);
        }).then(function (assertion) {
            return A.api('verify', $.extend({ token: token }, assertion));
        }).done(function (r) {
            location.href = r.redirect;
        }).fail(function (err) {
            if (err && err.name) A.toast(A.webauthnError(err), 'error');
            $btn.prop('disabled', false);
        });
    });
});
