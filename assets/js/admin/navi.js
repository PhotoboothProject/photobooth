$(function () {
    // init navi item
    getInitialNaviItem();

    // item click
    $('.navItem').on('click', function () {
        setNaviItem($(this)[0].id.replace('nav-', ''));
    });
});

function isElementInViewport(el) {
    let offset = 40;
    if ($('#activeTabLabel').is(':visible')) {
        offset = 100;
    }
    if (typeof jQuery === 'function' && el instanceof jQuery) {
        el = el[0];
    }
    const rect = el.getBoundingClientRect();
    const isActive = rect.top <= offset && rect.top >= -el.clientHeight;

    if (isActive) {
        return true;
    }

    return false;
}
$('.adminContent').on('scroll', function () {
    $('.adminSection.visible').each(function (idx, el) {
        if (isElementInViewport(el)) {
            const hash = window.location.hash;
            const urlHash = '#' + el.id;
            if (hash != urlHash) {
                window.history.pushState(null, null, urlHash);
                setNaviItem(el.id);
            }
        }
    });
});

function getInitialNaviItem() {
    if ($('.navItem')[0]) {
        const urlHash = window.location.hash;
        let hash = urlHash.replace('#', '');
        try {
            hash = decodeURIComponent(hash);
        } catch {
            hash = '';
        }
        const targetEl = hash ? document.getElementById(hash) : null;
        if (targetEl && !targetEl.classList.contains('hidden')) {
            setNaviItem(hash);
            targetEl.scrollIntoView();
        } else {
            $('.navItem').removeClass('isActive');
            const $firstVisible = $('.navItem').not('.hidden').first();
            $firstVisible.addClass('isActive');
            const itemName = $firstVisible.find('.naviLabel').html();
            $('#activeTabLabel').html(itemName);
        }
    }
}

function setNaviItem(item) {
    const navEl = document.getElementById('nav-' + item);
    if (!navEl) {
        return;
    }
    const $navItem = $(navEl);

    $('.navItem').removeClass('isActive');
    $navItem.addClass('isActive');

    const itemName = $navItem.find('.naviLabel').html();
    $('#activeTabLabel').html(itemName);

    const offset = $navItem.offset();
    if (!offset) {
        return;
    }
    const top = offset.top;
    const height = $(window).height();

    if (top <= height || top >= height) {
        $navItem.parents()[0].scrollIntoView({ block: 'end' });
    }
}

function toggleAdminNavi() {
    if ($('.adminNavi').hasClass('isActive')) {
        $('.adminNavi').removeClass('isActive');
    } else {
        $('.adminNavi').addClass('isActive');
    }
}

function closeAdminNavi() {
    $('.adminNavi').removeClass('isActive');
}

window.toggleAdminNavi = toggleAdminNavi;
window.closeAdminNavi = closeAdminNavi;
