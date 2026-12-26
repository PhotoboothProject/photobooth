/* globals photoBooth photoboothTools */
/*
 * This script checks for new pictures in regular intervals.
 * If changes are detected, the page will automatically be reloaded.
 *
 * Needs:
 * - jQuery
 * - photoBooth & photoboothTools Javascript
 *
 * Remarks:
 * - Not made for highly demanded pages (as pages is requested regulary
 *   and would pile up in high load with thausend of users)
 * - Instead of reloading, adding the pictures directly would be an
 *   improvement, but would need further changes in gallery-templates
 *
 */

// Size of the DB - is used to determine changes
let lastDBSize = -1;
let syncingGalleryAdd = 0;
// Interval, the page is checked (/ms)
const interval = 1000 * config.gallery.db_check_time;
// URL to request for changes
const ajaxurl = environment.publicFolders.api + '/gallery.php?status';

/*
 * Keep lastDBSize in sync when the local viewer adds an AI image so it does not auto-reload.
 */
document.addEventListener('photobooth.galleryImageAdded', () => {
    syncingGalleryAdd += 1;
    $.getJSON({
        url: ajaxurl,
        success: function (result) {
            if (result && typeof result.dbsize !== 'undefined') {
                lastDBSize = result.dbsize;
            }
        }
    }).always(() => {
        syncingGalleryAdd = Math.max(0, syncingGalleryAdd - 1);
    });
});

/*
 * This function will be called if there are new pictures
 */

function dbUpdated() {
    photoboothTools.console.log('DB is updated - refreshing');
    //location.reload(true); //Alternative
    photoboothTools.reloadPage();
}

const isUpdateSuppressed = () =>
    syncingGalleryAdd > 0 || window.photoboothAi?.isGalleryActive?.() || photoBooth.isTimeOutPending();

const checkForUpdates = function () {
    if (isUpdateSuppressed()) {
        // If there is user interaction or an active gallery AI session, do not check for updates
        photoboothTools.console.logDev('Timeout pending, waiting to refresh the standalone gallery');

        return;
    }
    $.getJSON({
        url: ajaxurl,
        success: function (result) {
            if (isUpdateSuppressed()) {
                return;
            }
            const currentDBSize = result.dbsize;
            if (lastDBSize != currentDBSize && lastDBSize != -1) {
                dbUpdated();
            }
            lastDBSize = currentDBSize;
        }
    });
};
setInterval(checkForUpdates, interval);
