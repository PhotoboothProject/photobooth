let adminToastTimer = null;

// eslint-disable-next-line no-unused-vars
function openToast(msg, type = 'isSuccess', duration = 2000) {
    const $toast = $('.adminToast');
    if ($toast.length === 0) {
        return;
    }

    $toast.removeClass('isSuccess isError isWarning').addClass('isActive ' + type);
    $toast.find('.headline').text(msg);

    const $icon = $toast.find('.adminToast-icon');
    $icon.removeClass('fa-check fa-times fa-triangle-exclamation');
    if (type === 'isError') {
        $icon.addClass('fa-times');
    } else if (type === 'isWarning') {
        $icon.addClass('fa-triangle-exclamation');
    } else {
        $icon.addClass('fa-check');
    }

    if (adminToastTimer !== null) {
        window.clearTimeout(adminToastTimer);
    }
    adminToastTimer = window.setTimeout(function () {
        $toast.removeClass('isActive');
        adminToastTimer = null;
    }, duration);
}
