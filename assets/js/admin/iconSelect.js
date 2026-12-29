/* eslint n/no-unsupported-features/node-builtins: "off" */
/* globals csrf photoboothTools */

const MAX_ICON_GRID_ITEMS = 600;
let activeIconPicker = null;
let lastIconPickerTrigger = null;

function getSharedIconPickerModal() {
    return document.getElementById('adminSharedIconPickerModal');
}

function getPickerDefaultIcon(picker) {
    return normalizeEventSymbolValue(picker?.getAttribute('data-default-icon') || 'camera');
}
const CUSTOM_IMAGE_PREFIX = 'image:';
const CUSTOM_IMAGE_CATEGORY = 'custom-images';
const CUSTOM_IMAGE_DIRECTORY = 'private/images/event-symbols/';
const ICON_UPLOAD_FIELD = 'event_symbol_image';
const ADMIN_API_URL = '../api/admin.php';
const STYLE_FILTER_OPTIONS = [
    { id: 'all', key: 'event_symbol:style_all', fallback: 'All styles' },
    { id: 'solid', key: 'event_symbol:style_solid', fallback: 'Solid / Filled' },
    { id: 'outline', key: 'event_symbol:style_outline', fallback: 'Outline / Regular' },
    { id: 'duotone', key: 'event_symbol:style_duotone', fallback: 'Duotone' },
    { id: 'brands', key: 'event_symbol:style_brands', fallback: 'Brands' }
];

const CATEGORY_TRANSLATION_KEYS = {
    all: 'event_symbol:category_all',
    event: 'event_symbol:category_event',
    photo: 'event_symbol:category_photo',
    love: 'event_symbol:category_love',
    food: 'event_symbol:category_food',
    nature: 'event_symbol:category_nature',
    music: 'event_symbol:category_music',
    people: 'event_symbol:category_people',
    time: 'event_symbol:category_time',
    tools: 'event_symbol:category_tools',
    legacy: 'event_symbol:category_legacy',
    'custom-images': 'event_symbol:category_custom_images'
};

const LEGACY_TO_LUCIDE_MAP = {
    'fa-camera': 'camera',
    'fa-camera-retro': 'camera',
    'fa-birthday-cake': 'cake',
    'fa-gift': 'gift',
    'fa-tree': 'tree-pine',
    'fa-snowflake': 'snowflake',
    'fa-heart-o': 'heart',
    'fa-regular fa-heart': 'heart',
    'fa-solid fa-heart': 'heart',
    'fa-solid fa-heart-pulse': 'heart-pulse',
    'fa-brands fa-apple': 'apple',
    'fa-anchor': 'anchor',
    'fa-light fa-champagne-glasses': 'party-popper',
    'fa-champagne-glasses': 'party-popper',
    'fa-gears': 'cog',
    'fa-cogs': 'cog',
    'fa-users': 'users'
};

function translateLabel(key, fallback) {
    if (
        typeof photoboothTools !== 'undefined' &&
        photoboothTools &&
        photoboothTools.translations &&
        typeof photoboothTools.translations === 'object' &&
        typeof photoboothTools.getTranslation === 'function'
    ) {
        try {
            const translated = photoboothTools.getTranslation(key);
            if (typeof translated === 'string' && translated !== '' && translated !== key) {
                return translated;
            }
        } catch {
            // Fallback below
        }
    }

    return fallback;
}

function getCategoryTitle(categoryId, fallback) {
    const key = CATEGORY_TRANSLATION_KEYS[String(categoryId || '').trim()];
    if (!key) {
        return fallback || String(categoryId || '');
    }

    return translateLabel(key, fallback || String(categoryId || ''));
}

function normalizeLucideName(value) {
    return String(value || '')
        .trim()
        .toLowerCase()
        .replace(/[^a-z0-9-]+/g, '-')
        .replace(/-+/g, '-')
        .replace(/^-|-$/g, '');
}

function isFontAwesomeValue(value) {
    const normalized = String(value || '')
        .trim()
        .toLowerCase();
    if (!normalized) {
        return false;
    }
    if (LEGACY_TO_LUCIDE_MAP[normalized]) {
        return true;
    }
    return /(^|\s)fa($|\s)|fa-[a-z0-9-]+/.test(normalized);
}

function sanitizeFontAwesomeClasses(value) {
    const raw = String(value || '')
        .trim()
        .toLowerCase()
        .replace(/^fa:/, '');
    if (!raw) {
        return '';
    }

    const styleClasses = ['fa-solid', 'fa-regular', 'fa-brands', 'fa-light', 'fa-thin', 'fa-sharp', 'fa-classic'];
    const tokens = raw.split(/\s+/);
    const unique = {};
    const classes = [];
    let hasIconClass = false;

    tokens.forEach((token) => {
        const t = token.trim();
        if (!t || !/^fa(?:-[a-z0-9-]+)?$/.test(t)) {
            return;
        }
        if (unique[t]) {
            return;
        }
        unique[t] = true;
        classes.push(t);
        if (t.startsWith('fa-') && styleClasses.indexOf(t) === -1) {
            hasIconClass = true;
        }
    });

    if (!hasIconClass) {
        return '';
    }

    if (!unique.fa) {
        classes.unshift('fa');
    }

    return classes.join(' ');
}

function isIconifyValue(value) {
    const raw = String(value || '')
        .trim()
        .toLowerCase();
    if (!raw) {
        return false;
    }

    const cleaned = raw.startsWith('iconify:') ? raw.slice(8) : raw;
    return /^[a-z0-9]+(?:-[a-z0-9]+)*:[a-z0-9][a-z0-9._-]*$/.test(cleaned);
}

function normalizeIconifyValue(value) {
    let raw = String(value || '')
        .trim()
        .toLowerCase();
    if (!raw) {
        return '';
    }

    raw = raw.startsWith('iconify:') ? raw.slice(8) : raw;
    const parts = raw.split(':');
    if (parts.length !== 2) {
        return '';
    }

    const prefix = parts[0]
        .replace(/[^a-z0-9-]+/g, '')
        .replace(/-+/g, '-')
        .replace(/^-|-$/g, '');
    const icon = parts[1]
        .replace(/[^a-z0-9._-]+/g, '-')
        .replace(/-+/g, '-')
        .replace(/^[-._]+|[-._]+$/g, '');

    if (!prefix || !icon) {
        return '';
    }

    return `${prefix}:${icon}`;
}

function looksLikeCustomImagePath(value) {
    const normalized = String(value || '')
        .trim()
        .replace(/\\/g, '/')
        .replace(/^\/+/, '')
        .toLowerCase();
    return normalized.indexOf(CUSTOM_IMAGE_DIRECTORY) === 0;
}

function normalizeCustomImageValue(value) {
    let raw = String(value || '').trim();
    if (!raw) {
        return '';
    }

    if (raw.toLowerCase().startsWith(CUSTOM_IMAGE_PREFIX)) {
        raw = raw.slice(CUSTOM_IMAGE_PREFIX.length);
    }

    raw = raw
        .replace(/\\/g, '/')
        .replace(/^\/+/, '')
        .replace(/\/{2,}/g, '/');

    if (!raw || raw.indexOf('..') !== -1 || raw.indexOf('\0') !== -1) {
        return '';
    }

    if (!/^[A-Za-z0-9._/-]+$/.test(raw)) {
        return '';
    }

    if (raw.toLowerCase().indexOf(CUSTOM_IMAGE_DIRECTORY) !== 0) {
        return '';
    }

    if (!/\.(svg|png|jpe?g|webp|gif|avif)$/i.test(raw)) {
        return '';
    }

    return `${CUSTOM_IMAGE_PREFIX}${raw}`;
}

function isCustomImageValue(value) {
    return normalizeCustomImageValue(value) !== '';
}

function buildPublicPath(relativePath) {
    const normalized = String(relativePath || '').replace(/^\/+/, '');
    if (!normalized) {
        return '';
    }

    const base =
        typeof environment !== 'undefined' && environment && typeof environment.baseUrl === 'string'
            ? environment.baseUrl
            : '/';
    const basePath = base.endsWith('/') ? base : `${base}/`;
    return new URL(normalized, `${window.location.origin}${basePath}`).toString();
}

function normalizeEventSymbolValue(value) {
    let raw = String(value || '').trim();
    if (!raw) {
        return 'camera';
    }

    if (raw.toLowerCase().startsWith(CUSTOM_IMAGE_PREFIX) || looksLikeCustomImagePath(raw)) {
        const customImage = normalizeCustomImageValue(raw);
        return customImage || 'camera';
    }

    const lower = raw.toLowerCase();
    if (lower.indexOf('lucide:') === 0) {
        raw = raw.slice(7);
    } else if (lower.indexOf('fa:') === 0) {
        raw = raw.slice(3);
    } else if (lower.indexOf('iconify:') === 0) {
        raw = raw.slice(8);
    }

    if (isFontAwesomeValue(raw)) {
        return sanitizeFontAwesomeClasses(raw) || 'fa fa-camera';
    }

    if (isIconifyValue(raw)) {
        const iconifyName = normalizeIconifyValue(raw);
        return iconifyName ? `iconify:${iconifyName}` : 'iconify:mdi:camera';
    }

    return normalizeLucideName(raw) || 'camera';
}

function mapLegacyToLucide(value) {
    const normalized = String(value || '')
        .trim()
        .toLowerCase();
    if (LEGACY_TO_LUCIDE_MAP[normalized]) {
        return LEGACY_TO_LUCIDE_MAP[normalized];
    }

    const tokens = normalized.split(/\s+/);
    for (let i = 0; i < tokens.length; i++) {
        if (LEGACY_TO_LUCIDE_MAP[tokens[i]]) {
            return LEGACY_TO_LUCIDE_MAP[tokens[i]];
        }
    }

    return 'camera';
}

function humanizeIconName(iconName) {
    return String(iconName || '')
        .replace(/[._]/g, '-')
        .split('-')
        .filter((part) => part)
        .map((part) => part.charAt(0).toUpperCase() + part.slice(1))
        .join(' ');
}

function getFileBasename(pathValue) {
    const normalized = String(pathValue || '')
        .replace(/\\/g, '/')
        .split('/');
    const fileName = normalized.length ? normalized[normalized.length - 1] : '';
    return fileName.replace(/\.[^.]+$/, '');
}

function getCatalogFromPicker(picker) {
    const script = picker.querySelector('.adminIconSelection-catalog');
    if (!script || !script.textContent) {
        return null;
    }

    try {
        const parsed = JSON.parse(script.textContent);
        if (!parsed || typeof parsed !== 'object') {
            return null;
        }

        return {
            categories: Array.isArray(parsed.categories) ? parsed.categories : [],
            icons: Array.isArray(parsed.icons) ? parsed.icons : []
        };
    } catch {
        return null;
    }
}

function getLegacyIconsFromPicker(picker) {
    const script = picker.querySelector('.adminIconSelection-legacy-icons');
    if (script && script.textContent) {
        try {
            const parsed = JSON.parse(script.textContent);
            if (Array.isArray(parsed)) {
                return parsed;
            }
        } catch {
            // fallback below
        }
    }

    return [
        { value: 'fa-camera', label: 'Camera' },
        { value: 'fa-camera-retro', label: 'Camera Retro' },
        { value: 'fa-birthday-cake', label: 'Birthday Cake' },
        { value: 'fa-gift', label: 'Gift' },
        { value: 'fa-tree', label: 'Tree' },
        { value: 'fa-snowflake', label: 'Snowflake' },
        { value: 'fa-solid fa-heart', label: 'Heart (Filled)' },
        { value: 'fa-regular fa-heart', label: 'Heart' },
        { value: 'fa-anchor', label: 'Anchor' },
        { value: 'fa-users', label: 'People' }
    ];
}

function fallbackCatalog() {
    return {
        categories: [
            { id: 'all', title: getCategoryTitle('all', 'All'), source: 'system' },
            { id: 'event', title: getCategoryTitle('event', 'Event/Party'), source: 'mixed' },
            { id: 'photo', title: getCategoryTitle('photo', 'Photo/Media'), source: 'mixed' },
            { id: 'legacy', title: getCategoryTitle('legacy', 'Classic (FA)'), source: 'legacy' },
            {
                id: CUSTOM_IMAGE_CATEGORY,
                title: getCategoryTitle(CUSTOM_IMAGE_CATEGORY, 'Custom images'),
                source: 'custom'
            }
        ],
        icons: [
            {
                provider: 'lucide',
                value: 'camera',
                label: 'Camera',
                categories: ['photo', 'event'],
                search: 'camera photo event'
            },
            {
                provider: 'lucide',
                value: 'heart',
                label: 'Heart',
                categories: ['love', 'event'],
                search: 'heart love event'
            },
            {
                provider: 'lucide',
                value: 'cake',
                label: 'Cake',
                categories: ['food', 'event'],
                search: 'cake party event'
            }
        ]
    };
}

function normalizeCategories(rawCategories) {
    if (!Array.isArray(rawCategories)) {
        return ['all'];
    }

    const unique = {};
    const categories = [];
    rawCategories.forEach((category) => {
        const id = String(category || '').trim();
        if (!id || unique[id]) {
            return;
        }
        unique[id] = true;
        categories.push(id);
    });

    if (!unique.all) {
        categories.push('all');
    }

    return categories;
}

function createEntryFromCatalogItem(item) {
    if (!item || typeof item !== 'object') {
        return null;
    }

    const rawValue = String(item.value || '').trim();
    const normalizedValue = normalizeEventSymbolValue(rawValue);
    if (!normalizedValue) {
        return null;
    }

    let provider = String(item.provider || '')
        .trim()
        .toLowerCase();
    if (!provider) {
        if (isCustomImageValue(normalizedValue)) {
            provider = 'image';
        } else if (isFontAwesomeValue(normalizedValue)) {
            provider = 'fa';
        } else if (isIconifyValue(normalizedValue)) {
            provider = 'iconify';
        } else {
            provider = 'lucide';
        }
    }

    const label = String(item.label || humanizeIconName(rawValue || normalizedValue));
    const categories = normalizeCategories(item.categories || []);

    const entry = {
        provider: provider,
        value: normalizedValue,
        label: label,
        categories: categories,
        searchText: `${normalizedValue} ${label.toLowerCase()} ${String(item.search || '').toLowerCase()}`,
        lucideName: '',
        iconifyName: '',
        faClasses: '',
        imagePath: '',
        imageSrc: ''
    };

    if (provider === 'fa') {
        entry.faClasses = sanitizeFontAwesomeClasses(normalizedValue);
        if (!entry.faClasses) {
            return null;
        }
        entry.lucideName = mapLegacyToLucide(normalizedValue);
    } else if (provider === 'iconify') {
        const iconifyName = normalizeIconifyValue(normalizedValue);
        if (!iconifyName) {
            return null;
        }
        entry.iconifyName = iconifyName;
    } else if (provider === 'image') {
        const imageValue = normalizeCustomImageValue(normalizedValue);
        if (!imageValue) {
            return null;
        }
        entry.value = imageValue;
        entry.imagePath = imageValue.slice(CUSTOM_IMAGE_PREFIX.length);
        entry.imageSrc = buildPublicPath(entry.imagePath);
        if (!entry.imageSrc) {
            return null;
        }
        if (!entry.label || entry.label === entry.value) {
            entry.label = humanizeIconName(getFileBasename(entry.imagePath));
        }
        entry.categories = normalizeCategories([CUSTOM_IMAGE_CATEGORY]);
    } else {
        const lucideName = normalizeLucideName(normalizedValue);
        if (!lucideName) {
            return null;
        }
        entry.lucideName = lucideName;
    }

    return entry;
}

function createEntryFromRawValue(value) {
    const normalizedValue = normalizeEventSymbolValue(value);
    if (!normalizedValue) {
        return null;
    }

    let provider = 'lucide';
    if (isCustomImageValue(normalizedValue)) {
        provider = 'image';
    } else if (isFontAwesomeValue(normalizedValue)) {
        provider = 'fa';
    } else if (isIconifyValue(normalizedValue)) {
        provider = 'iconify';
    }

    const rawLabel =
        provider === 'image' ? humanizeIconName(getFileBasename(normalizedValue)) : humanizeIconName(normalizedValue);

    return createEntryFromCatalogItem({
        provider: provider,
        value: normalizedValue,
        label: rawLabel,
        categories: provider === 'image' ? [CUSTOM_IMAGE_CATEGORY] : ['event'],
        search: normalizedValue
    });
}

function buildPickerEntries(picker) {
    const entries = [];
    const seenValues = {};

    const catalog = getCatalogFromPicker(picker) || fallbackCatalog();
    catalog.icons.forEach((item) => {
        const entry = createEntryFromCatalogItem(item);
        if (!entry || seenValues[entry.value]) {
            return;
        }

        seenValues[entry.value] = true;
        entries.push(entry);
    });

    const legacyIcons = getLegacyIconsFromPicker(picker);
    legacyIcons.forEach((item) => {
        const normalizedValue = normalizeEventSymbolValue(item && item.value ? item.value : '');
        const faClasses = sanitizeFontAwesomeClasses(normalizedValue);
        if (!faClasses || seenValues[normalizedValue]) {
            return;
        }

        seenValues[normalizedValue] = true;
        const label = item && item.label ? String(item.label) : normalizedValue;
        const lucideFallback = mapLegacyToLucide(normalizedValue);
        const itemCategories = Array.isArray(item && item.categories)
            ? Array.from(new Set(['legacy', 'all', ...item.categories.filter((id) => typeof id === 'string' && id)]))
            : ['legacy', 'all'];

        entries.push({
            provider: 'fa',
            value: normalizedValue,
            label: label,
            categories: itemCategories,
            searchText: `${normalizedValue} ${label.toLowerCase()} ${lucideFallback} ${itemCategories.join(' ')} legacy`,
            lucideName: lucideFallback,
            iconifyName: '',
            faClasses: faClasses,
            imagePath: '',
            imageSrc: ''
        });
    });

    return entries;
}

function buildCategoryList(picker, entries) {
    const catalog = getCatalogFromPicker(picker) || fallbackCatalog();
    const available = {};
    entries.forEach((entry) => {
        entry.categories.forEach((id) => {
            available[id] = true;
        });
    });

    const result = [];
    const seen = {};

    catalog.categories.forEach((item) => {
        if (!item || typeof item !== 'object') {
            return;
        }

        const id = String(item.id || '').trim();
        const title = getCategoryTitle(id, String(item.title || '').trim());
        if (!id || !title || seen[id] || !available[id]) {
            return;
        }

        seen[id] = true;
        result.push({ id: id, title: title, source: String(item.source || 'system') });
    });

    if (!seen.all) {
        result.unshift({ id: 'all', title: getCategoryTitle('all', 'All'), source: 'system' });
    }

    return result;
}

function renderLucideIcons(root = document) {
    if (!window.lucide || !window.lucide.createIcons || !window.lucide.icons) {
        return;
    }

    const scope = root && typeof root.querySelectorAll === 'function' ? root : document;
    if (!scope.querySelector('[data-lucide]')) {
        return;
    }

    window.lucide.createIcons({
        icons: window.lucide.icons,
        root: scope
    });

    scope.querySelectorAll('.event-symbol-icon.lucide, .screensaver-event-icon.lucide').forEach((svg) => {
        svg.setAttribute('stroke-width', '2.8');
    });
}

function escapeAttribute(value) {
    return String(value || '')
        .replace(/&/g, '&amp;')
        .replace(/"/g, '&quot;')
        .replace(/'/g, '&#39;')
        .replace(/</g, '&lt;')
        .replace(/>/g, '&gt;');
}

function renderEntryIcon(entry, sizeClass) {
    const wrapClass = `adminIconSelection-iconWrap ${escapeAttribute(sizeClass)}`;

    if (entry.provider === 'fa') {
        return `<span class="${wrapClass}" aria-hidden="true"><i class="${escapeAttribute(entry.faClasses)} adminIconSelection-faIcon"></i></span>`;
    }

    if (entry.provider === 'iconify') {
        return `<span class="${wrapClass}" aria-hidden="true"><iconify-icon icon="${escapeAttribute(entry.iconifyName)}" class="adminIconSelection-iconifyIcon"></iconify-icon></span>`;
    }

    if (entry.provider === 'image') {
        return `<span class="${wrapClass}" aria-hidden="true"><img src="${escapeAttribute(entry.imageSrc)}" class="adminIconSelection-imageIcon" alt="" loading="lazy" /></span>`;
    }

    return `<span class="${wrapClass}" aria-hidden="true"><i data-lucide="${escapeAttribute(entry.lucideName)}" class="adminIconSelection-lucideIcon h-full w-full"></i></span>`;
}

function findEntryByValue(picker, value) {
    const state = picker._iconPickerState;
    if (!state) {
        return null;
    }

    const normalized = normalizeEventSymbolValue(value);
    for (let i = 0; i < state.entries.length; i++) {
        if (state.entries[i].value === normalized) {
            return state.entries[i];
        }
    }

    return null;
}

function updateCategoryButtons(picker, activeCategory) {
    picker.querySelectorAll('.adminIconSelection-theme').forEach((button) => {
        const isActive = button.getAttribute('data-icon-category') === activeCategory;
        button.classList.toggle('bg-brand-1', isActive);
        button.classList.toggle('text-white', isActive);
        button.classList.toggle('border-brand-1', isActive);
        button.classList.toggle('bg-white', !isActive);
        button.classList.toggle('text-gray-700', !isActive);
    });
}

function updateDeleteCustomImageButton(picker, value) {
    const button = picker.querySelector('.adminIconSelection-deleteImage');
    if (!button) {
        return;
    }

    const normalized = normalizeEventSymbolValue(value);
    const isCustom = isCustomImageValue(normalized);

    button.classList.toggle('hidden', !isCustom);
    if (isCustom) {
        button.setAttribute('data-icon-value', normalized);
    } else {
        button.removeAttribute('data-icon-value');
    }
}

function updatePickerPreview(picker, value, hydrateLucide = true) {
    const modal = getSharedIconPickerModal();
    const entry = findEntryByValue(modal || picker, value) || createEntryFromRawValue(value);
    const previewButton = picker.querySelector('.adminIconSelection-open');
    const currentText = picker.querySelector('.adminIconSelection-current');
    const isSpin = picker.getAttribute('data-icon-spin') === '1';

    if (!previewButton || !entry) {
        return;
    }

    const wrapClasses = `adminIconSelection-iconWrap--preview text-brand-1${isSpin ? ' ui-symbol-spin' : ''}`;
    previewButton.innerHTML =
        entry.provider === 'fa' && isSpin && !/(^|\s)fa-spin(\s|$)/.test(entry.faClasses)
            ? renderEntryIcon(
                  { ...entry, faClasses: `${entry.faClasses} fa-spin` },
                  'adminIconSelection-iconWrap--preview text-brand-1'
              )
            : entry.provider === 'fa'
              ? renderEntryIcon(entry, 'adminIconSelection-iconWrap--preview text-brand-1')
              : renderEntryIcon(entry, wrapClasses);
    if (currentText) {
        currentText.textContent = normalizeEventSymbolValue(entry.value);
    }

    const modalDirectInput =
        activeIconPicker === picker && modal ? modal.querySelector('.adminIconSelection-directInput') : null;
    if (modalDirectInput) {
        modalDirectInput.value = normalizeEventSymbolValue(entry.value);
    }

    updateDeleteCustomImageButton(picker, entry.value);
    if (hydrateLucide) {
        renderLucideIcons(previewButton);
    }
}

function setPickerIcon(picker, value) {
    const input = picker.querySelector('.adminIconSelection-input');
    if (!input) {
        return;
    }

    const fallback = getPickerDefaultIcon(picker);
    const normalized = String(value || '').trim() === '' ? fallback : normalizeEventSymbolValue(value);
    input.value = normalized;
    updatePickerPreview(picker, normalized);
    input.dispatchEvent(new Event('input', { bubbles: true }));
    input.dispatchEvent(new Event('change', { bubbles: true }));
}

function buildIconButton(modal, entry) {
    const targetPicker = activeIconPicker;
    const selectedValue = normalizeEventSymbolValue(
        targetPicker?.querySelector('.adminIconSelection-input')?.value || getPickerDefaultIcon(targetPicker)
    );

    const isSelected = selectedValue === entry.value;
    const tile = document.createElement('div');
    tile.className =
        'adminIconSelection-item min-h-20 rounded-lg border p-2 flex flex-col items-center justify-center gap-1 transition text-[11px] ' +
        (entry.provider === 'image' ? 'min-h-24 ' : '') +
        (isSelected
            ? 'border-brand-1 bg-brand-1/10 text-brand-1'
            : 'border-gray-300 bg-white text-gray-700 hover:border-brand-1 hover:text-brand-1');
    tile.setAttribute('data-icon-name', entry.value);

    const selectButton = document.createElement('button');
    selectButton.type = 'button';
    selectButton.className = 'w-full flex flex-col items-center justify-center gap-1 cursor-pointer';
    selectButton.setAttribute('title', `${entry.label} (${entry.value})`);
    selectButton.innerHTML = renderEntryIcon(entry, 'adminIconSelection-iconWrap--grid');

    const labelSpan = document.createElement('span');
    labelSpan.className = 'block text-center leading-tight break-words';
    labelSpan.textContent = entry.label;
    selectButton.appendChild(labelSpan);

    selectButton.addEventListener('click', function () {
        if (activeIconPicker) {
            setPickerIcon(activeIconPicker, entry.value);
        }
        closeAdminIconSelect();
    });

    tile.appendChild(selectButton);

    if (entry.provider === 'image') {
        const deleteButton = document.createElement('button');
        deleteButton.type = 'button';
        deleteButton.className = 'adminIconSelection-itemDelete';
        deleteButton.textContent = translateLabel('event_symbol:delete_image', 'Delete image');
        deleteButton.addEventListener('click', function (event) {
            event.preventDefault();
            event.stopPropagation();
            deleteCustomImage(modal, entry.value);
        });
        tile.appendChild(deleteButton);
    }

    return tile;
}

function detectIconStyle(entry) {
    if (!entry || entry.provider === 'image') {
        return 'other';
    }
    if (entry.provider === 'lucide') {
        return 'outline';
    }
    const value = String(entry.value || '').toLowerCase();
    if (entry.provider === 'fa') {
        if (value.includes('fa-brands')) {
            return 'brands';
        }
        if (
            value.includes('fa-regular') ||
            value.includes('fa-light') ||
            value.includes('fa-thin') ||
            value.endsWith('-o')
        ) {
            return 'outline';
        }
        return 'solid';
    }
    if (/(duotone|duo-|bulk|two-tone|twotone|contrast)/.test(value)) {
        return 'duotone';
    }
    if (/(outline|outlined|-line$|-line-|light|thin|stroke|linear)/.test(value)) {
        return 'outline';
    }
    if (/(solid|fill|filled|bold)/.test(value)) {
        return 'solid';
    }
    return 'outline';
}

function updateStyleButtons(picker, activeStyle) {
    picker.querySelectorAll('.adminIconSelection-style').forEach((button) => {
        const isActive = button.getAttribute('data-icon-style') === activeStyle;
        button.classList.toggle('bg-brand-1', isActive);
        button.classList.toggle('text-white', isActive);
        button.classList.toggle('border-brand-1', isActive);
        button.classList.toggle('bg-gray-100', !isActive);
        button.classList.toggle('text-gray-700', !isActive);
        button.classList.toggle('border-gray-300', !isActive);
    });
}

function renderStyleButtons(picker) {
    const state = picker._iconPickerState;
    const stylesContainer = picker.querySelector('.adminIconSelection-styles');
    if (!stylesContainer || !state) {
        return;
    }

    const activeCategory = state.activeCategory || 'all';
    const availableStyles = {};
    state.entries.forEach((entry) => {
        if (activeCategory !== 'all' && entry.categories.indexOf(activeCategory) === -1) {
            return;
        }
        const style = detectIconStyle(entry);
        if (style !== 'other') {
            availableStyles[style] = true;
        }
    });

    const visibleOptions = STYLE_FILTER_OPTIONS.filter(
        (option) => option.id === 'all' || Boolean(availableStyles[option.id])
    );
    if (visibleOptions.length <= 2) {
        state.activeStyle = 'all';
        stylesContainer.innerHTML = '';
        stylesContainer.classList.add('hidden');
        return;
    }

    if (state.activeStyle !== 'all' && !availableStyles[state.activeStyle]) {
        state.activeStyle = 'all';
    }

    stylesContainer.classList.remove('hidden');
    stylesContainer.innerHTML = '';
    visibleOptions.forEach((option) => {
        const button = document.createElement('button');
        button.type = 'button';
        button.setAttribute('data-icon-style', option.id);
        button.className =
            'adminIconSelection-style px-2 py-0.5 rounded-md text-[11px] font-medium border border-gray-300 bg-gray-100 text-gray-700 hover:border-brand-1 hover:text-brand-1 transition';
        button.textContent = translateLabel(option.key, option.fallback);
        button.addEventListener('click', function () {
            picker._iconPickerState.activeStyle = option.id;
            updateStyleButtons(picker, option.id);
            renderIconGridForPicker(picker);
        });
        stylesContainer.appendChild(button);
    });

    updateStyleButtons(picker, state.activeStyle || 'all');
}

function renderIconGridForPicker(picker) {
    const grid = picker.querySelector('.adminIconSelection-grid');
    if (!grid || !picker._iconPickerState) {
        return;
    }

    const state = picker._iconPickerState;
    const query = String(state.searchQuery || '')
        .trim()
        .toLowerCase();
    const activeCategory = state.activeCategory || 'all';
    const activeStyle = state.activeStyle || 'all';

    const filtered = state.entries.filter((entry) => {
        if (activeCategory !== 'all' && entry.categories.indexOf(activeCategory) === -1) {
            return false;
        }

        if (activeStyle !== 'all' && detectIconStyle(entry) !== activeStyle) {
            return false;
        }

        if (!query) {
            return true;
        }

        return entry.searchText.indexOf(query) !== -1;
    });

    grid.innerHTML = '';
    if (filtered.length === 0) {
        const noIconsLabel = translateLabel('event_symbol:no_icons_found', 'No icons found for this filter.');
        grid.innerHTML = `<div class="col-span-full text-center text-sm text-gray-500 py-8">${escapeAttribute(noIconsLabel)}</div>`;
        return;
    }

    const visible = filtered.slice(0, MAX_ICON_GRID_ITEMS);
    visible.forEach((entry) => {
        grid.appendChild(buildIconButton(picker, entry));
    });

    if (filtered.length > MAX_ICON_GRID_ITEMS) {
        const hint = document.createElement('div');
        hint.className = 'col-span-full text-center text-xs text-gray-500 py-2';
        const hiddenCount = filtered.length - MAX_ICON_GRID_ITEMS;
        const hiddenTemplate = translateLabel(
            'event_symbol:hidden_icons_hint',
            '%d more icons hidden. Please narrow down search or category.'
        );
        hint.textContent = hiddenTemplate.replace('%d', String(hiddenCount));
        grid.appendChild(hint);
    }

    renderLucideIcons(grid);
}

function renderCategoryButtons(picker) {
    const state = picker._iconPickerState;
    const themesContainer = picker.querySelector('.adminIconSelection-themes');
    if (!themesContainer || !state) {
        return;
    }

    themesContainer.innerHTML = '';
    state.categories.forEach((category) => {
        const button = document.createElement('button');
        button.type = 'button';
        button.setAttribute('data-icon-category', category.id);
        button.className =
            'adminIconSelection-theme px-2 py-1 rounded-full text-xs border border-gray-300 bg-white text-gray-700 hover:border-brand-1 hover:text-brand-1 transition';
        button.textContent = category.title;
        button.addEventListener('click', function () {
            picker._iconPickerState.activeCategory = category.id;
            picker._iconPickerState.activeStyle = 'all';
            updateCategoryButtons(picker, category.id);
            renderStyleButtons(picker);
            renderIconGridForPicker(picker);
        });
        themesContainer.appendChild(button);
    });

    updateCategoryButtons(picker, state.activeCategory || 'all');
    renderStyleButtons(picker);
}

function refreshPickerCategories(picker) {
    if (!picker._iconPickerState) {
        return;
    }

    const state = picker._iconPickerState;
    const categories = buildCategoryList(picker, state.entries);
    state.categories = categories;

    if (!categories.some((item) => item.id === state.activeCategory)) {
        state.activeCategory = categories.some((item) => item.id === 'all') ? 'all' : categories[0]?.id || 'all';
    }

    renderCategoryButtons(picker);
}

function updateUploadFileName(picker) {
    const fileInput = picker.querySelector('.adminIconSelection-uploadInput');
    const fileNameElement = picker.querySelector('.adminIconSelection-uploadFileName');
    if (!fileInput || !fileNameElement) {
        return;
    }

    const emptyLabel =
        fileNameElement.getAttribute('data-empty-label') ||
        translateLabel('event_symbol:upload_no_file_selected', 'No file selected');
    const fileName =
        fileInput.files && fileInput.files.length > 0 && fileInput.files[0] && fileInput.files[0].name
            ? fileInput.files[0].name
            : emptyLabel;

    fileNameElement.textContent = fileName;
    fileNameElement.setAttribute('title', fileName);
    fileNameElement.classList.toggle('is-empty', fileName === emptyLabel);
}

function setUploadStatus(picker, message, type) {
    const status = picker.querySelector('.adminIconSelection-uploadStatus');
    if (!status) {
        return;
    }

    status.textContent = message || '';
    status.classList.remove('text-gray-600', 'text-rose-600', 'text-emerald-600');

    if (type === 'error') {
        status.classList.add('text-rose-600');
    } else if (type === 'success') {
        status.classList.add('text-emerald-600');
    } else {
        status.classList.add('text-gray-600');
    }
}

function upsertEntry(picker, entry) {
    if (!picker._iconPickerState || !entry) {
        return;
    }

    const state = picker._iconPickerState;
    const normalizedValue = normalizeEventSymbolValue(entry.value);
    const existingIndex = state.entries.findIndex((item) => item.value === normalizedValue);

    if (existingIndex >= 0) {
        state.entries[existingIndex] = entry;
    } else {
        state.entries.push(entry);
    }

    refreshPickerCategories(picker);
    renderIconGridForPicker(picker);
}

function removeEntryByValue(picker, value) {
    if (!picker._iconPickerState) {
        return;
    }

    const normalizedValue = normalizeEventSymbolValue(value);
    const state = picker._iconPickerState;
    state.entries = state.entries.filter((entry) => entry.value !== normalizedValue);

    refreshPickerCategories(picker);
    renderIconGridForPicker(picker);
}

async function postIconAction(formData) {
    if (typeof csrf !== 'undefined' && csrf && csrf.key && csrf.token) {
        formData.append(csrf.key, csrf.token);
    }

    const response = await fetch(ADMIN_API_URL, {
        method: 'POST',
        body: formData,
        credentials: 'same-origin'
    });

    const payload = await response.json().catch(() => ({
        status: 'error',
        message: translateLabel('event_symbol:invalid_server_response', 'Invalid server response.')
    }));

    if (!response.ok || !payload || payload.status !== 'success') {
        const message =
            payload && payload.message
                ? payload.message
                : translateLabel('event_symbol:request_failed', 'Request failed.');
        throw new Error(message);
    }

    return payload;
}

async function refreshIconCatalogIfStale(picker) {
    if (
        !picker ||
        picker.getAttribute('data-icon-catalog-stale') !== '1' ||
        picker.getAttribute('data-icon-catalog-loading') === '1'
    ) {
        return;
    }

    picker.setAttribute('data-icon-catalog-loading', '1');
    const data = new FormData();
    data.append('type', 'event_symbol_catalog');

    try {
        const payload = await postIconAction(data);
        if (!payload.catalog || typeof payload.catalog !== 'object') {
            return;
        }

        const catalogNode = picker.querySelector('.adminIconSelection-catalog');
        if (catalogNode) {
            catalogNode.textContent = JSON.stringify(payload.catalog);
        }

        const state = picker._iconPickerState;
        if (!state) {
            return;
        }

        state.entries = buildPickerEntries(picker);
        state.categories = buildCategoryList(picker, state.entries);
        if (!state.categories.some((item) => item.id === state.activeCategory)) {
            state.activeCategory = state.categories.some((item) => item.id === 'all')
                ? 'all'
                : state.categories[0]?.id || 'all';
        }
        renderCategoryButtons(picker);
        updateCategoryButtons(picker, state.activeCategory);
        renderIconGridForPicker(picker);
        picker.setAttribute('data-icon-catalog-stale', '0');
    } catch {
        // Offline or slow remote API: keep cached/fallback icons silently.
    } finally {
        picker.removeAttribute('data-icon-catalog-loading');
    }
}

async function uploadCustomImage(picker) {
    const fileInput = picker.querySelector('.adminIconSelection-uploadInput');
    const uploadButton = picker.querySelector('.adminIconSelection-uploadBtn');

    if (!fileInput || !fileInput.files || fileInput.files.length === 0) {
        setUploadStatus(
            picker,
            translateLabel('event_symbol:upload_select_file_first', 'Please select a file first.'),
            'error'
        );
        return;
    }

    const file = fileInput.files[0];
    const data = new FormData();
    data.append('type', 'event_symbol_upload');
    data.append(ICON_UPLOAD_FIELD, file);

    if (uploadButton) {
        uploadButton.disabled = true;
    }

    setUploadStatus(picker, translateLabel('event_symbol:upload_in_progress', 'Uploading...'), 'info');

    try {
        const payload = await postIconAction(data);
        const entry = createEntryFromCatalogItem(payload.icon || null);
        if (entry) {
            picker._iconPickerState.activeCategory = CUSTOM_IMAGE_CATEGORY;
            upsertEntry(picker, entry);
            if (activeIconPicker) {
                setPickerIcon(activeIconPicker, entry.value);
            }
            setUploadStatus(
                picker,
                payload.message || translateLabel('event_symbol:upload_success', 'Image uploaded.'),
                'success'
            );
        } else {
            setUploadStatus(
                picker,
                translateLabel(
                    'event_symbol:upload_success_but_unreadable',
                    'Upload succeeded, but icon entry could not be read.'
                ),
                'error'
            );
        }

        fileInput.value = '';
        updateUploadFileName(picker);
    } catch (error) {
        setUploadStatus(
            picker,
            error.message || translateLabel('event_symbol:upload_failed', 'Upload failed.'),
            'error'
        );
    } finally {
        if (uploadButton) {
            uploadButton.disabled = false;
        }
    }
}

async function deleteCustomImage(picker, value) {
    const normalizedValue = normalizeEventSymbolValue(value);
    if (!isCustomImageValue(normalizedValue)) {
        setUploadStatus(
            picker,
            translateLabel('event_symbol:no_custom_image_selected', 'No custom image is currently selected.'),
            'error'
        );
        return;
    }

    const data = new FormData();
    data.append('type', 'event_symbol_delete');
    data.append('value', normalizedValue);

    setUploadStatus(picker, translateLabel('event_symbol:delete_in_progress', 'Deleting image...'), 'info');

    try {
        const payload = await postIconAction(data);
        const modal = getSharedIconPickerModal() || picker;
        removeEntryByValue(modal, normalizedValue);

        document.querySelectorAll('.adminIconSelection').forEach((fieldPicker) => {
            const input = fieldPicker.querySelector('.adminIconSelection-input');
            if (input && normalizeEventSymbolValue(input.value) === normalizedValue) {
                setPickerIcon(fieldPicker, getPickerDefaultIcon(fieldPicker));
            }
        });

        setUploadStatus(
            modal,
            payload.message || translateLabel('event_symbol:delete_success', 'Image deleted.'),
            'success'
        );
    } catch (error) {
        setUploadStatus(
            getSharedIconPickerModal() || picker,
            error.message || translateLabel('event_symbol:delete_failed', 'Delete failed.'),
            'error'
        );
    }
}

function initSharedIconPickerModal() {
    const modal = getSharedIconPickerModal();
    if (!modal || modal.getAttribute('data-icon-picker-init') === '1') {
        return modal;
    }

    const entries = buildPickerEntries(modal);
    const categories = buildCategoryList(modal, entries);
    const activeCategory = categories.some((item) => item.id === 'all') ? 'all' : categories[0]?.id || 'all';

    modal._iconPickerState = {
        entries: entries,
        categories: categories,
        activeCategory: activeCategory,
        activeStyle: 'all',
        searchQuery: ''
    };

    renderCategoryButtons(modal);

    const searchInput = modal.querySelector('.adminIconSelection-search');
    if (searchInput) {
        searchInput.addEventListener('input', function () {
            modal._iconPickerState.searchQuery = this.value || '';
            renderIconGridForPicker(modal);
        });
    }

    const directInput = modal.querySelector('.adminIconSelection-directInput');
    const directApply = modal.querySelector('.adminIconSelection-directApply');

    if (directInput && directApply) {
        const applyDirect = () => {
            if (activeIconPicker) {
                setPickerIcon(activeIconPicker, directInput.value || getPickerDefaultIcon(activeIconPicker));
            }
            renderIconGridForPicker(modal);
        };
        directApply.addEventListener('click', applyDirect);
        directInput.addEventListener('keydown', function (event) {
            if (event.key === 'Enter') {
                event.preventDefault();
                applyDirect();
            }
        });
    }

    const uploadButton = modal.querySelector('.adminIconSelection-uploadBtn');
    const uploadInput = modal.querySelector('.adminIconSelection-uploadInput');
    if (uploadInput) {
        uploadInput.addEventListener('change', function () {
            updateUploadFileName(modal);
        });
        updateUploadFileName(modal);
    }

    if (uploadButton) {
        uploadButton.addEventListener('click', function () {
            uploadCustomImage(modal);
        });
    }

    updateCategoryButtons(modal, activeCategory);
    modal.setAttribute('data-icon-picker-init', '1');
    return modal;
}

function initAdminIconSelection(picker) {
    if (!picker || picker.getAttribute('data-icon-picker-init') === '1') {
        return;
    }

    const valueInput = picker.querySelector('.adminIconSelection-input');
    if (valueInput) {
        valueInput.addEventListener('change', function () {
            const fallback = getPickerDefaultIcon(picker);
            const normalized =
                String(this.value || '').trim() === '' ? fallback : normalizeEventSymbolValue(this.value);
            this.value = normalized;
            updatePickerPreview(picker, normalized);
        });

        const initial =
            String(valueInput.value || '').trim() === ''
                ? getPickerDefaultIcon(picker)
                : normalizeEventSymbolValue(valueInput.value);
        valueInput.value = initial;
        updatePickerPreview(picker, initial, false);
    }

    const deleteButton = picker.querySelector('.adminIconSelection-deleteImage');
    if (deleteButton) {
        deleteButton.addEventListener('click', function () {
            const selectedValue =
                this.getAttribute('data-icon-value') || picker.querySelector('.adminIconSelection-input')?.value || '';
            deleteCustomImage(picker, selectedValue);
        });
    }

    picker.setAttribute('data-icon-picker-init', '1');
}

function initAllAdminIconSelections() {
    document.querySelectorAll('.adminIconSelection').forEach((picker) => {
        initAdminIconSelection(picker);
    });
}

function handleIconPickerKeydown(event) {
    if (event.key === 'Escape') {
        const modal = getSharedIconPickerModal();
        if (modal && modal.classList.contains('isOpen')) {
            event.preventDefault();
            closeAdminIconSelect();
        }
    }
}

// eslint-disable-next-line no-unused-vars
function openAdminIconSelect(element) {
    const picker = element.closest('.adminIconSelection');
    const modal = initSharedIconPickerModal();
    if (!picker || !modal) {
        return;
    }

    initAdminIconSelection(picker);
    const isFieldChanged = activeIconPicker !== picker;
    activeIconPicker = picker;
    lastIconPickerTrigger = element;
    const searchInput = modal.querySelector('.adminIconSelection-search');
    if (isFieldChanged && modal._iconPickerState) {
        modal._iconPickerState.searchQuery = '';
        modal._iconPickerState.activeStyle = 'all';
        if (searchInput) {
            searchInput.value = '';
        }
        renderStyleButtons(modal);
    }
    setUploadStatus(modal, '', 'info');
    renderIconGridForPicker(modal);
    modal.setAttribute('data-icon-grid-rendered', '1');
    modal.classList.add('isOpen');
    refreshIconCatalogIfStale(modal);

    if (searchInput) {
        searchInput.focus();
    }

    const directInput = modal.querySelector('.adminIconSelection-directInput');
    const currentValue = picker.querySelector('.adminIconSelection-input')?.value || getPickerDefaultIcon(picker);
    if (directInput) {
        directInput.value = normalizeEventSymbolValue(currentValue);
    }
}

function closeAdminIconSelect() {
    const modal = getSharedIconPickerModal();
    if (modal) {
        modal.classList.remove('isOpen');
    }
    const trigger = lastIconPickerTrigger;
    lastIconPickerTrigger = null;
    activeIconPicker = null;
    if (trigger && typeof trigger.focus === 'function') {
        trigger.focus();
    }
}

$(function () {
    initAllAdminIconSelections();
    renderLucideIcons(document);
    document.addEventListener('keydown', handleIconPickerKeydown);
});
