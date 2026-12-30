import { Controller } from '@hotwired/stimulus';

let controllerInstanceSeq = 0;

const FORBIDDEN_MAP_KEYS = new Set(['__proto__', 'constructor', 'prototype']);
const ALLOWED_TARGETS = new Set(['_self', '_blank', '_parent', '_top']);
const ALLOWED_BADGE_VARIANTS = new Set(['new', 'promo', 'info', 'warning', 'neutral', 'dark', 'custom']);
const SAFE_EXACT_HTML_ATTRS = new Set(['title', 'id', 'rel', 'download', 'hreflang', 'role', 'tabindex']);
const SAFE_SVG_TAGS = Object.freeze(Object.assign(Object.create(null), {
    g: 'g',
    path: 'path',
    circle: 'circle',
    ellipse: 'ellipse',
    rect: 'rect',
    line: 'line',
    polyline: 'polyline',
    polygon: 'polygon',
    defs: 'defs',
    clippath: 'clipPath',
    mask: 'mask',
    lineargradient: 'linearGradient',
    radialgradient: 'radialGradient',
    stop: 'stop',
}));
const SAFE_SVG_ATTRS = Object.freeze(Object.assign(Object.create(null), {
    viewbox: 'viewBox',
    d: 'd',
    fill: 'fill',
    'fill-opacity': 'fill-opacity',
    'fill-rule': 'fill-rule',
    stroke: 'stroke',
    'stroke-width': 'stroke-width',
    'stroke-linecap': 'stroke-linecap',
    'stroke-linejoin': 'stroke-linejoin',
    'stroke-miterlimit': 'stroke-miterlimit',
    'stroke-dasharray': 'stroke-dasharray',
    'stroke-dashoffset': 'stroke-dashoffset',
    'stroke-opacity': 'stroke-opacity',
    opacity: 'opacity',
    transform: 'transform',
    cx: 'cx',
    cy: 'cy',
    r: 'r',
    rx: 'rx',
    ry: 'ry',
    x: 'x',
    y: 'y',
    x1: 'x1',
    y1: 'y1',
    x2: 'x2',
    y2: 'y2',
    width: 'width',
    height: 'height',
    points: 'points',
    'clip-rule': 'clip-rule',
    'clip-path': 'clip-path',
    mask: 'mask',
    id: 'id',
    offset: 'offset',
    'stop-color': 'stop-color',
    'stop-opacity': 'stop-opacity',
    gradientunits: 'gradientUnits',
    gradienttransform: 'gradientTransform',
    fx: 'fx',
    fy: 'fy',
    fr: 'fr',
    'vector-effect': 'vector-effect',
    'paint-order': 'paint-order',
}));
const BUILTIN_MEGA_EXTRA_KEYS = new Set(['megaColumns', 'bannerImage', 'bannerTitle', 'bannerText', 'bannerUrl', 'bannerCta']);
const MAX_SVG_CACHE_SIZE = 300;
const MAX_SVG_DOM_DEPTH = 24;
const MAX_SVG_DOM_ELEMENTS = 500;
const MAX_IMPORT_FILE_BYTES = 512 * 1024;
const MAX_IMPORT_NODES = 500;
const MAX_SERVER_NODES = 5000;
let globalSvgIdCounter = 0;

const ICON_PATHS = Object.freeze(Object.assign(Object.create(null), {
    home: '<path d="M15 21v-8a1 1 0 0 0-1-1h-4a1 1 0 0 0-1 1v8"/><path d="M3 10a2 2 0 0 1 .709-1.528l7-5.999a2 2 0 0 1 2.582 0l7 5.999A2 2 0 0 1 21 10v9a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2z"/>',
    'shopping-bag': '<path d="M6 2 3 6v14a2 2 0 0 0 2 2h14a2 2 0 0 0 2-2V6l-3-4Z"/><path d="M3 6h18"/><path d="M16 10a4 4 0 0 1-8 0"/>',
    'shopping-cart': '<circle cx="8" cy="21" r="1"/><circle cx="19" cy="21" r="1"/><path d="M2.05 2.05h2l2.66 12.42a2 2 0 0 0 2 1.58h9.78a2 2 0 0 0 1.95-1.57l1.65-7.43H5.12"/>',
    tag: '<path d="M12.586 2.586A2 2 0 0 0 11.172 2H4a2 2 0 0 0-2 2v7.172a2 2 0 0 0 .586 1.414l8.704 8.704a2.426 2.426 0 0 0 3.42 0l6.58-6.58a2.426 2.426 0 0 0 0-3.42z"/><circle cx="7.5" cy="7.5" r=".5" fill="currentColor"/>',
    star: '<polygon points="12 2 15.09 8.26 22 9.27 17 14.14 18.18 21.02 12 17.77 5.82 21.02 7 14.14 2 9.27 8.91 8.26 12 2"/>',
    heart: '<path d="M19 14c1.49-1.46 3-3.21 3-5.5A5.5 5.5 0 0 0 16.5 3c-1.76 0-3 .5-4.5 2-1.5-1.5-2.74-2-4.5-2A5.5 5.5 0 0 0 2 8.5c0 2.3 1.5 4.05 3 5.5l7 7Z"/>',
    gift: '<rect x="3" y="8" width="18" height="4" rx="1"/><path d="M12 8v13"/><path d="M19 12v7a2 2 0 0 1-2 2H7a2 2 0 0 1-2-2v-7"/><path d="M7.5 8a2.5 2.5 0 0 1 0-5A4.8 8 0 0 1 12 8a4.8 8 0 0 1 4.5-5 2.5 2.5 0 0 1 0 5"/>',
    percent: '<line x1="19" x2="5" y1="5" y2="19"/><circle cx="6.5" cy="6.5" r="2.5"/><circle cx="17.5" cy="17.5" r="2.5"/>',
    sparkles: '<path d="M9.937 15.5A2 2 0 0 0 8.5 14.063l-6.135-1.582a.5.5 0 0 1 0-.962L8.5 9.936A2 2 0 0 0 9.937 8.5l1.582-6.135a.5.5 0 0 1 .963 0L14.063 8.5A2 2 0 0 0 15.5 9.937l6.135 1.581a.5.5 0 0 1 0 .964L15.5 14.063a2 2 0 0 0-1.437 1.437l-1.582 6.135a.5.5 0 0 1-.963 0z"/>',
    flame: '<path d="M8.5 14.5A2.5 2.5 0 0 0 11 12c0-1.38-.5-2-1-3-1.072-2.143-.224-4.054 2-6 .5 2.5 2 4.9 4 6.5 2 1.6 3 3.5 3 5.5a7 7 0 1 1-14 0c0-1.153.433-2.294 1-3a2.5 2.5 0 0 0 2.5 2.5z"/>',
    zap: '<path d="M4 14a1 1 0 0 1-.78-1.63l9.9-10.2a.5.5 0 0 1 .86.46l-1.92 6.02A1 1 0 0 0 13 10h7a1 1 0 0 1 .78 1.63l-9.9 10.2a.5.5 0 0 1-.86-.46l1.92-6.02A1 1 0 0 0 11 14z"/>',
    award: '<circle cx="12" cy="8" r="6"/><path d="M15.477 12.89 17 22l-5-3-5 3 1.523-9.11"/>',
    package: '<path d="m7.5 4.27 9 5.15"/><path d="M21 8a2 2 0 0 0-1-1.73l-7-4a2 2 0 0 0-2 0l-7 4A2 2 0 0 0 3 8v8a2 2 0 0 0 1 1.73l7 4a2 2 0 0 0 2 0l7-4A2 2 0 0 0 21 16Z"/><path d="m3.3 7 8.7 5 8.7-5"/><path d="M12 22V12"/>',
    truck: '<path d="M14 18V6a2 2 0 0 0-2-2H4a2 2 0 0 0-2 2v11a1 1 0 0 0 1 1h2"/><path d="M15 18H9"/><path d="M19 18h2a1 1 0 0 0 1-1v-3.65a1 1 0 0 0-.22-.624l-3.48-4.35A1 1 0 0 0 17.52 8H14"/><circle cx="17" cy="18" r="2"/><circle cx="7" cy="18" r="2"/>',
    store: '<path d="m2 7 4.41-4.41A2 2 0 0 1 7.83 2h8.34a2 2 0 0 1 1.42.59L22 7"/><path d="M4 12v8a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2v-8"/><path d="M15 22v-4a2 2 0 0 0-2-2h-2a2 2 0 0 0-2 2v4"/><path d="M2 7h20"/>',
    building: '<rect width="16" height="20" x="4" y="2" rx="2" ry="2"/><path d="M9 22v-4h6v4"/><path d="M8 6h.01"/><path d="M16 6h.01"/><path d="M12 6h.01"/><path d="M12 10h.01"/><path d="M12 14h.01"/><path d="M16 10h.01"/><path d="M16 14h.01"/><path d="M8 10h.01"/><path d="M8 14h.01"/>',
    briefcase: '<path d="M16 20V4a2 2 0 0 0-2-2h-4a2 2 0 0 0-2 2v16"/><rect width="20" height="14" x="2" y="6" rx="2"/>',
    layers: '<polygon points="12 2 2 7 12 12 22 7 12 2"/><polyline points="2 17 12 22 22 17"/><polyline points="2 12 12 17 22 12"/>',
    grid: '<rect width="7" height="7" x="3" y="3" rx="1"/><rect width="7" height="7" x="14" y="3" rx="1"/><rect width="7" height="7" x="14" y="14" rx="1"/><rect width="7" height="7" x="3" y="14" rx="1"/>',
    list: '<line x1="8" x2="21" y1="6" y2="6"/><line x1="8" x2="21" y1="12" y2="12"/><line x1="8" x2="21" y1="18" y2="18"/><line x1="3" x2="3.01" y1="6" y2="6"/><line x1="3" x2="3.01" y1="12" y2="12"/><line x1="3" x2="3.01" y1="18" y2="18"/>',
    folder: '<path d="M20 20a2 2 0 0 0 2-2V8a2 2 0 0 0-2-2h-7.9a2 2 0 0 1-1.69-.9L9.6 3.9A2 2 0 0 0 7.93 3H4a2 2 0 0 0-2 2v13a2 2 0 0 0 2 2Z"/>',
    'file-text': '<path d="M15 2H6a2 2 0 0 0-2 2v16a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V7Z"/><path d="M14 2v4a2 2 0 0 0 2 2h4"/><path d="M10 9H8"/><path d="M16 13H8"/><path d="M16 17H8"/>',
    'book-open': '<path d="M2 3h6a4 4 0 0 1 4 4v14a3 3 0 0 0-3-3H2z"/><path d="M22 3h-6a4 4 0 0 0-4 4v14a3 3 0 0 1 3-3h7z"/>',
    newspaper: '<path d="M4 22h16a2 2 0 0 0 2-2V4a2 2 0 0 0-2-2H8a2 2 0 0 0-2 2v16a2 2 0 0 1-2 2Zm0 0a2 2 0 0 1-2-2v-9c0-1.1.9-2 2-2h2"/>',
    image: '<rect width="18" height="18" x="3" y="3" rx="2" ry="2"/><circle cx="9" cy="9" r="2"/><path d="m21 15-3.086-3.086a2 2 0 0 0-2.828 0L6 21"/>',
    video: '<path d="m16 13 5.223 3.482a.5.5 0 0 0 .777-.416V7.87a.5.5 0 0 0-.752-.432L16 10.5"/><rect x="2" y="6" width="14" height="12" rx="2"/>',
    phone: '<path d="M22 16.92v3a2 2 0 0 1-2.18 2 19.79 19.79 0 0 1-8.63-3.07 19.5 19.5 0 0 1-6-6 19.79 19.79 0 0 1-3.07-8.67A2 2 0 0 1 4.11 2h3a2 2 0 0 1 2 1.72 12.84 12.84 0 0 0 .7 2.81 2 2 0 0 1-.45 2.11L8.09 9.91a16 16 0 0 0 6 6l1.27-1.27a2 2 0 0 1 2.11-.45 12.84 12.84 0 0 0 2.81.7A2 2 0 0 1 22 16.92z"/>',
    mail: '<rect width="20" height="16" x="2" y="4" rx="2"/><path d="m22 7-8.97 5.7a1.94 1.94 0 0 1-2.06 0L2 7"/>',
    'message-circle': '<path d="M7.9 20A9 9 0 1 0 4 16.1L2 22Z"/>',
    'map-pin': '<path d="M20 10c0 4.993-5.539 10.193-7.399 11.799a1 1 0 0 1-1.202 0C9.539 20.193 4 14.993 4 10a8 8 0 0 1 16 0"/><circle cx="12" cy="10" r="3"/>',
    globe: '<circle cx="12" cy="12" r="10"/><path d="M12 2a14.5 14.5 0 0 0 0 20 14.5 14.5 0 0 0 0-20"/><path d="M2 12h20"/>',
    compass: '<circle cx="12" cy="12" r="10"/><polygon points="16.24 7.76 14.12 14.12 7.76 16.24 9.88 9.88 16.24 7.76"/>',
    search: '<circle cx="11" cy="11" r="8"/><path d="m21 21-4.3-4.3"/>',
    settings: '<circle cx="12" cy="12" r="3"/><path d="M19.4 15a1.65 1.65 0 0 0 .33 1.82l.06.06a2 2 0 0 1-2.83 2.83l-.06-.06a1.65 1.65 0 0 0-1.82-.33 1.65 1.65 0 0 0-1 1.51V21a2 2 0 0 1-4 0v-.09A1.65 1.65 0 0 0 9 19.4a1.65 1.65 0 0 0-1.82.33l-.06.06a2 2 0 0 1-2.83-2.83l.06-.06a1.65 1.65 0 0 0 .33-1.82 1.65 1.65 0 0 0-1.51-1H3a2 2 0 0 1 0-4h.09A1.65 1.65 0 0 0 4.6 9a1.65 1.65 0 0 0-.33-1.82l-.06-.06a2 2 0 0 1 2.83-2.83l.06.06a1.65 1.65 0 0 0 1.82.33H9a1.65 1.65 0 0 0 1-1.51V3a2 2 0 0 1 4 0v.09a1.65 1.65 0 0 0 1 1.51 1.65 1.65 0 0 0 1.82-.33l.06-.06a2 2 0 0 1 2.83 2.83l-.06.06a1.65 1.65 0 0 0-.33 1.82V9a1.65 1.65 0 0 0 1.51 1H21a2 2 0 0 1 0 4h-.09a1.65 1.65 0 0 0-1.51 1z"/>',
    user: '<path d="M19 21v-2a4 4 0 0 0-4-4H9a4 4 0 0 0-4 4v2"/><circle cx="12" cy="7" r="4"/>',
    users: '<path d="M16 21v-2a4 4 0 0 0-4-4H6a4 4 0 0 0-4 4v2"/><circle cx="9" cy="7" r="4"/><path d="M22 21v-2a4 4 0 0 0-3-3.87"/><path d="M16 3.13a4 4 0 0 1 0 7.75"/>',
    shield: '<path d="M20 13c0 5-3.5 7.5-7.66 8.95a1 1 0 0 1-.67-.01C7.5 20.5 4 18 4 13V6a1 1 0 0 1 1-1c2 0 4.5-1.2 6.24-2.72a1.17 1.17 0 0 1 1.52 0C14.51 3.81 17 5 19 5a1 1 0 0 1 1 1z"/>',
    lock: '<rect width="18" height="11" x="3" y="11" rx="2" ry="2"/><path d="M7 11V7a5 5 0 0 1 10 0v4"/>',
    bell: '<path d="M6 8a6 6 0 0 1 12 0c0 7 3 9 3 9H3s3-2 3-9"/><path d="M10.3 21a1.94 1.94 0 0 0 3.4 0"/>',
    calendar: '<path d="M8 2v4"/><path d="M16 2v4"/><rect width="18" height="18" x="3" y="4" rx="2"/><path d="M3 10h18"/>',
    clock: '<circle cx="12" cy="12" r="10"/><polyline points="12 6 12 12 16 14"/>',
    info: '<circle cx="12" cy="12" r="10"/><path d="M12 16v-4"/><path d="M12 8h.01"/>',
    'help-circle': '<circle cx="12" cy="12" r="10"/><path d="M9.09 9a3 3 0 0 1 5.83 1c0 2-3 3-3 3"/><path d="M12 17h.01"/>',
    'external-link': '<path d="M15 3h6v6"/><path d="M10 14 21 3"/><path d="M18 13v6a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2V8a2 2 0 0 1 2-2h6"/>',
    link: '<path d="M10 13a5 5 0 0 0 7.54.54l3-3a5 5 0 0 0-7.07-7.07l-1.72 1.71"/><path d="M14 11a5 5 0 0 0-7.54-.54l-3 3a5 5 0 0 0 7.07 7.07l1.71-1.71"/>',
    download: '<path d="M21 15v4a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2v-4"/><polyline points="7 10 12 15 17 10"/><line x1="12" x2="12" y1="15" y2="3"/>',
    bookmark: '<path d="m19 21-7-4-7 4V5a2 2 0 0 1 2-2h10a2 2 0 0 1 2 2v16z"/>',
    coffee: '<path d="M10 2v2"/><path d="M14 2v2"/><path d="M16 8a1 1 0 0 1 1 1v8a4 4 0 0 1-4 4H7a4 4 0 0 1-4-4V9a1 1 0 0 1 1-1h14a4 4 0 1 1 0 8h-1"/><path d="M6 2v2"/>',
    'pen-tool': '<path d="M15.707 21.293a1 1 0 0 1-1.414 0l-1.586-1.586a1 1 0 0 1 0-1.414l5.586-5.586a1 1 0 0 1 1.414 0l1.586 1.586a1 1 0 0 1 0 1.414z"/><path d="m18 13-1.375-6.874a1 1 0 0 0-.746-.776L3.235 2.028a1 1 0 0 0-1.207 1.207L5.35 15.879a1 1 0 0 0 .776.746L13 18"/><path d="m2.3 2.3 7.286 7.286"/><circle cx="11" cy="11" r="2"/>',
    wrench: '<path d="M14.7 6.3a1 1 0 0 0 0 1.4l1.6 1.6a1 1 0 0 0 1.4 0l3.77-3.77a6 6 0 0 1-7.94 7.94l-6.91 6.91a2.12 2.12 0 0 1-3-3l6.91-6.91a6 6 0 0 1 7.94-7.94l-3.76 3.76z"/>',
    cpu: '<rect width="16" height="16" x="4" y="4" rx="2"/><rect width="6" height="6" x="9" y="9" rx="1"/><path d="M15 2v2"/><path d="M15 20v2"/><path d="M2 15h2"/><path d="M2 9h2"/><path d="M20 15h2"/><path d="M20 9h2"/><path d="M9 2v2"/><path d="M9 20v2"/>',
    smartphone: '<rect width="14" height="20" x="5" y="2" rx="2" ry="2"/><path d="M12 18h.01"/>',
    monitor: '<rect width="20" height="14" x="2" y="3" rx="2"/><line x1="8" x2="16" y1="21" y2="21"/><line x1="12" x2="12" y1="17" y2="21"/>',
    'check-circle': '<circle cx="12" cy="12" r="10"/><path d="m9 12 2 2 4-4"/>',
}));

const UI_PATHS = Object.freeze(Object.assign(Object.create(null), {
    grip: '<circle cx="9" cy="5" r="1.4" fill="currentColor" stroke="none"/><circle cx="15" cy="5" r="1.4" fill="currentColor" stroke="none"/><circle cx="9" cy="12" r="1.4" fill="currentColor" stroke="none"/><circle cx="15" cy="12" r="1.4" fill="currentColor" stroke="none"/><circle cx="9" cy="19" r="1.4" fill="currentColor" stroke="none"/><circle cx="15" cy="19" r="1.4" fill="currentColor" stroke="none"/>',
    'chevron-down': '<path d="m6 9 6 6 6-6"/>',
    'arrow-up': '<path d="m18 15-6-6-6 6"/>',
    'arrow-down': '<path d="m6 9 6 6 6-6"/>',
    'arrow-up-to-line': '<path d="M5 3h14"/><path d="m18 13-6-6-6 6"/><path d="M12 7v14"/>',
    'arrow-down-to-line': '<path d="M12 3v14"/><path d="m6 11 6 6 6-6"/><path d="M5 21h14"/>',
    outdent: '<path d="M9 14 4 9l5-5"/><path d="M20 20v-7a4 4 0 0 0-4-4H4"/>',
    indent: '<path d="m15 10 5 5-5 5"/><path d="M4 4v7a4 4 0 0 0 4 4h12"/>',
    'corner-down-right': '<polyline points="15 10 20 15 15 20"/><path d="M4 4v7a4 4 0 0 0 4 4h12"/>',
    move: '<path d="m16 3 4 4-4 4"/><path d="M20 7H4"/><path d="m8 21-4-4 4-4"/><path d="M4 17h16"/>',
    scissors: '<circle cx="6" cy="6" r="3"/><path d="M8.12 8.12 12 12"/><path d="M20 4 8.12 15.88"/><circle cx="6" cy="18" r="3"/><path d="M14.8 14.8 20 20"/>',
    pencil: '<path d="M21.174 6.812a1 1 0 0 0-3.986-3.987L3.842 16.174a2 2 0 0 0-.5.83l-1.321 4.352a.5.5 0 0 0 .623.622l4.353-1.32a2 2 0 0 0 .83-.497z"/><path d="m15 5 4 4"/>',
    trash: '<path d="M3 6h18"/><path d="M19 6v14c0 1-1 2-2 2H7c-1 0-2-1-2-2V6"/><path d="M8 6V4c0-1 1-2 2-2h4c1 0 2 1 2 2v2"/>',
    x: '<path d="M18 6 6 18"/><path d="m6 6 12 12"/>',
    check: '<path d="M20 6 9 17l-5-5"/>',
    'git-branch': '<line x1="6" x2="6" y1="3" y2="15"/><circle cx="18" cy="6" r="3"/><circle cx="6" cy="18" r="3"/><path d="M18 9a9 9 0 0 1-9 9"/>',
    'refresh-cw': '<path d="M3 12a9 9 0 0 1 9-9 9.75 9.75 0 0 1 6.74 2.74L21 8"/><path d="M21 3v5h-5"/><path d="M21 12a9 9 0 0 1-9 9 9.75 9.75 0 0 1-6.74-2.74L3 16"/><path d="M8 16H3v5"/>',
    copy: '<rect width="14" height="14" x="8" y="8" rx="2" ry="2"/><path d="M4 16c-1.1 0-2-.9-2-2V4c0-1.1.9-2 2-2h10c1.1 0 2 .9 2 2"/>',
    'alert-triangle': '<path d="m21.73 18-8-14a2 2 0 0 0-3.48 0l-8 14A2 2 0 0 0 4 21h16a2 2 0 0 0 1.73-3"/><path d="M12 9v4"/><path d="M12 17h.01"/>',
    eye: '<path d="M2.062 12.348a1 1 0 0 1 0-.696 10.75 10.75 0 0 1 19.876 0 1 1 0 0 1 0 .696 10.75 10.75 0 0 1-19.876 0"/><circle cx="12" cy="12" r="3"/>',
    history: '<path d="M3 12a9 9 0 1 0 9-9 9.75 9.75 0 0 0-6.74 2.74L3 8"/><path d="M3 3v5h5"/><path d="M12 7v5l4 2"/>',
    plus: '<path d="M5 12h14"/><path d="M12 5v14"/>',
}));

/**
 * LiveUX MenuBuilderBundle — Zero-Dependency Stimulus Controller
 *
 * Features:
 * - Pointer Events 3-zone drag-and-drop (before / after / inside + drag-right to nest)
 * - Lazy-loaded pluggable entity sources with debounced server-side search & pagination
 * - Persistent multi-selection across searches
 * - Inline node editing, Undo/Redo, maxDepth enforcement, dirty state, Form input sync
 */
export default class extends Controller {
    static targets = [
        'menuBar',
        'menuCodeBadge',
        'treeRoot',
        'sourcesMount',
        'customLinkBox',
        'menuName',
        'hiddenInput',
        'itemCount',
        'mobileItemCount',
        'dirtyBadge',
        'serverDraftBadge',
        'undoBtn',
        'redoBtn',
        'saveBtn',
        'saveDraftBtn',
        'toast',
        'moveBanner',
        'moveModal',
        'utilityModal',
        'compactBtn',
        'selectModeBtn',
        'serverDraftBanner',
        'draftBanner',
        'brokenBanner',
        'staleBanner',
        'bulkBar',
        'importFileInput',
        'treeSearchInput',
        'insertTargetSelect',
        'localeBar',
        'localeCopyBanner',
        'filterPills',
        'contextMenu',
        'workspace',
        'tabTreeBtn',
        'tabSourcesBtn',
    ];

    static values = {
        code: String,
        menuTitle: { type: String, default: '' },
        locale: { type: String, default: '' },
        locales: { type: Array, default: [] },
        maxDepth: { type: Number, default: 4 },
        configuredMaxDepth: { type: Number, default: 4 },
        menuManagementEnabled: { type: Boolean, default: false },
        version: { type: String, default: '' },
        hasDraft: { type: Boolean, default: false },
        brokenIds: { type: Array, default: [] },
        staleLabels: { type: Object, default: {} },
        items: { type: Array, default: [] },
        sources: { type: Array, default: [] },
        availableMenus: { type: Array, default: [] },
        extraFields: { type: Object, default: {} },
        icons: { type: Array, default: [] },
        uxIconsEnabled: { type: Boolean, default: false },
        iconifyEnabled: { type: Boolean, default: false },
        iconLockAllowed: { type: Boolean, default: false },
        expressionEnabled: { type: Boolean, default: false },
        iconifyPrefixes: { type: Array, default: [] },
        iconsUrl: { type: String, default: '' },
        iconPreviewUrl: { type: String, default: '' },
        iconLockUrl: { type: String, default: '' },
        loadUrlTemplate: { type: String, default: '' },
        createMenuUrl: { type: String, default: '' },
        updateMenuUrl: { type: String, default: '' },
        deleteMenuUrl: { type: String, default: '' },
        revisionsUrlTemplate: { type: String, default: '' },
        editorUrlTemplate: { type: String, default: '' },
        iconSvgs: { type: Object, default: {} },
        lockedIcons: { type: Array, default: [] },
        saveUrl: { type: String, default: '' },
        cloneUrl: { type: String, default: '' },
        revisionsUrl: { type: String, default: '' },
        sourceUrlTemplate: { type: String, default: '' },
        subtreeUrlTemplate: { type: String, default: '' },
        dynamicUrlTemplate: { type: String, default: '' },
        fileManagerEnabled: { type: Boolean, default: false },
        fileManagerProfile: { type: String, default: 'default' },
        fileManagerDialogUrl: { type: String, default: '' },
        csrfToken: { type: String, default: '' },
        translations: { type: Object, default: {} },
    };

    connect() {
        this.instanceUid = `i${++controllerInstanceSeq}`;
        this.lastMenuBarSig = null;
        this.lastLocaleBarSig = null;
        this.lastInMenuSig = null;
        this.lastInsertTargetSig = null;
        this.lastFilterPillsSig = null;
        let hydratedFromHidden = false;
        let initialItems = this.itemsValue || [];
        if (this.hasHiddenInputTarget && typeof this.hiddenInputTarget.value === 'string' && this.hiddenInputTarget.value.trim() !== '') {
            try {
                const parsedHidden = JSON.parse(this.hiddenInputTarget.value);
                if (Array.isArray(parsedHidden)) {
                    initialItems = this.sanitizeImportedTree(parsedHidden, this.maxDepthValue, MAX_SERVER_NODES);
                    hydratedFromHidden = true;
                }
            } catch {
                // Fall back to server-rendered itemsValue if hidden input contains invalid JSON.
            }
        }
        this.items = hydratedFromHidden ? initialItems : this.normalizeNodeMaps(structuredClone(initialItems));
        this.serverSnapshotItems = this.normalizeNodeMaps(structuredClone(this.itemsValue || []));
        this.menuTitle = (this.menuTitleValue || '').trim()
            || (this.hasMenuNameTarget ? (this.menuNameTarget.textContent || '').trim() : '')
            || this.humanizeCode(this.codeValue);
        this.availableMenus = structuredClone(this.availableMenusValue || []);
        this.isManagingMenu = false;
        this.menuAbortController = null;
        this.menuSwitcherOpen = false;
        this.menuSwitcherQuery = '';
        this.menuSwitcherHighlightIdx = 0;
        this.lastModalTriggerNodeId = null;
        this.contextMenuNodeId = null;
        this.history = [];
        this.future = [];
        this.healthHistory = [];
        this.healthFuture = [];
        this.cleanSnapshotJson = JSON.stringify(this.items);
        this.dirty = false;
        this.mutationSeq = 0;
        this.menuContextEpoch = 0;
        this.editorFieldHistoryKey = null;
        this.customRolesModeForId = null;
        this.searchQuery = '';
        this.activeFilter = 'all';
        this.insertTarget = 'root:bottom';
        this.openEditorId = null;
        this.collapsedIds = new Set();
        this.brokenIds = new Set((this.brokenIdsValue || []).map(String));
        this.staleLabels = { ...(this.staleLabelsValue || {}) };
        this.serverSnapshotBrokenIds = Array.from(this.brokenIds);
        this.serverSnapshotStaleLabels = { ...this.staleLabels };
        this.localeSummaries = structuredClone(this.localesValue || []).map((s) => ({
            ...s,
            itemCount: Number(s.itemCount) || 0,
            savedItemCount: Number(s.itemCount) || 0,
            hasDraft: Boolean(s.hasDraft),
        }));
        this.sourceMap = new Map((this.sourcesValue || []).map((s) => [s.key, s]));
        this.duplicateKeys = new Map();
        this.treeIndex = null;
        this.iconPickerOpen = false;
        this.iconPickerQuery = '';
        this.iconAutoLock = true;
        this.svgCache = new Map();
        Object.entries(this.iconSvgsValue || {}).forEach(([k, v]) => this.cacheSvg(k, v));
        this.lockedIcons = new Set(this.lockedIconsValue || []);
        this.iconPickerState = {
            prefix: '',
            items: [],
            loading: false,
            error: false,
        };
        this.iconSearchTimer = null;
        this.iconPreviewTimer = null;
        this.filterTimer = null;
        this.draftSyncTimer = null;
        this.focusRafId = null;
        this.iconAbortController = null;
        this.iconPreviewAbortController = null;
        this.localeAbortController = null;
        this.revisionsAbortController = null;
        this.cloneAbortController = null;
        this.saveAbortController = null;
        this.createMenuAbortController = null;
        this.updateMenuAbortController = null;
        this.deleteMenuAbortController = null;
        this.isPickingMedia = false;
        this.activeAbortControllers = new Set();
        this.inFlightDetachIds = new Set();
        this.inFlightSubtrees = new Set();
        this.inFlightIconLocks = new Set();
        this.isCloning = false;
        this.selectMode = false;
        this.selectedIds = new Set();
        this.pendingDraft = null;
        this.previewPreset = 'navbar';
        this.previewRole = 'all';
        this.previewDate = '';
        this.previewMegaIndex = 0;
        this.sourceState = Object.create(null);
        this.searchTimers = Object.create(null);
        this.abortControllers = Object.create(null);
        this.dragState = null;
        this.dragRafId = null;
        this.autoScrollRafId = null;
        this.highlightTimer = null;
        this.lastPointerEvent = null;
        this.lastModalTriggerEl = null;
        this.isSaving = false;
        this.movingNodeId = null;
        this.moveModalNodeId = null;
        this.moveModalQuery = '';
        this.compactMode = false;
        this.lastFilterState = null;

        this.boundPointerMove = this.onPointerMove.bind(this);
        this.boundPointerUp = this.onPointerUp.bind(this);
        this.boundPointerCancel = (e) => {
            if (this.dragState && this.dragState.pointerId !== undefined && e?.pointerId !== undefined && e.pointerId !== this.dragState.pointerId) {
                return;
            }
            this.cancelDrag();
        };
        this.boundWindowBlur = this.cancelDrag.bind(this);
        this.boundKeyDown = this.onKeyDown.bind(this);
        this.boundBeforeUnload = this.onBeforeUnload.bind(this);
        this.boundDocumentClick = this.onDocumentClick.bind(this);
        this.boundContextDismiss = this.onContextDismiss.bind(this);
        this.boundBeforeCache = () => {
            this.flushPendingSync();
            if (this.hasHiddenInputTarget) {
                this.hiddenInputTarget.setAttribute('value', this.hiddenInputTarget.value);
                this.syncIconValuesSnapshot([this.items]);
            } else {
                this.syncDomValuesSnapshot();
            }
            const needsCleanTreeRender = Boolean(
                this.selectMode
                || this.movingNodeId
                || this.openEditorId
                || this.searchQuery.trim() !== ''
                || this.activeFilter !== 'all',
            );
            this.cleanupTransientDom();
            if (needsCleanTreeRender) {
                this.openEditorId = null;
                this.customRolesModeForId = null;
                this.closeIconPickerState();
                this.renderTree(false);
            }
        };
        this.boundFormSubmit = (e) => {
            this.flushPendingSync();
            if (this.focusFirstInvalidEditorInput()) {
                e?.preventDefault?.();
                e?.stopPropagation?.();
            }
        };
        this.boundElementKeyDown = (e) => {
            if (e.key === 'Enter' && this.hasHiddenInputTarget && e.target?.tagName === 'INPUT') {
                const type = String(e.target.type || '').toLowerCase();
                if (type !== 'submit' && type !== 'button' && type !== 'reset') {
                    e.preventDefault();
                }
            }
        };
        this.boundTreeClick = this.onTreeRootClick.bind(this);
        this.boundTreeChange = this.onTreeRootChange.bind(this);
        this.boundTreePointerDown = this.onTreeRootPointerDown.bind(this);
        this.boundTreeContextMenu = this.onTreeRootContextMenu.bind(this);
        if (this.hasTreeRootTarget) {
            this.treeRootTarget.addEventListener('click', this.boundTreeClick);
            this.treeRootTarget.addEventListener('change', this.boundTreeChange);
            this.treeRootTarget.addEventListener('pointerdown', this.boundTreePointerDown);
            this.treeRootTarget.addEventListener('contextmenu', this.boundTreeContextMenu);
        }
        this.hostForm = this.element.closest('form');
        if (this.hostForm) {
            this.hostForm.addEventListener('submit', this.boundFormSubmit, true);
        }
        this.element.addEventListener('keydown', this.boundElementKeyDown);
        document.addEventListener('keydown', this.boundKeyDown);
        document.addEventListener('click', this.boundDocumentClick);
        document.addEventListener('turbo:before-cache', this.boundBeforeCache);
        window.addEventListener('beforeunload', this.boundBeforeUnload);
        window.addEventListener('blur', this.boundWindowBlur);

        this.cleanupTransientDom();
        this.checkLocalDraft();
        this.syncCurrentMenuInCatalog();
        this.initSources();
        this.renderTree(false);
        this.syncHiddenInput(false);
    }

    cleanupTransientDom() {
        clearTimeout(this.toastTimer);
        clearTimeout(this.filterTimer);
        this.filterTimer = null;
        this.lastModalTriggerEl = null;
        this.lastModalTriggerNodeId = null;
        this.isPickingMedia = false;
        this.cancelDrag();
        this.closeMenuSwitcher();
        this.closeContextMenu();
        this.closeMoveModal();
        this.closeUtilityModal();
        this.compactMode = false;
        this.selectMode = false;
        this.selectedIds.clear();
        this.movingNodeId = null;
        this.searchQuery = '';
        this.activeFilter = 'all';
        this.lastFilterPillsSig = null;
        this.lastInsertTargetSig = null;
        if (this.hasTreeSearchInputTarget) {
            this.treeSearchInputTarget.value = '';
        }
        if (this.hasMoveModalTarget) {
            this.moveModalTarget.hidden = true;
            this.moveModalTarget.innerHTML = '';
            this.moveModalTarget.onclick = null;
            this.moveModalTarget.onkeydown = null;
        }
        if (this.hasUtilityModalTarget) {
            this.utilityModalTarget.hidden = true;
            this.utilityModalTarget.innerHTML = '';
            this.utilityModalTarget.onclick = null;
            this.utilityModalTarget.onkeydown = null;
        }
        if (this.hasContextMenuTarget) {
            this.contextMenuTarget.hidden = true;
            this.contextMenuTarget.innerHTML = '';
            this.contextMenuTarget.onkeydown = null;
        }
        if (this.hasBulkBarTarget) {
            this.bulkBarTarget.hidden = true;
            this.bulkBarTarget.innerHTML = '';
        }
        if (this.hasMoveBannerTarget) {
            this.moveBannerTarget.hidden = true;
            this.moveBannerTarget.innerHTML = '';
        }
        if (this.hasToastTarget) {
            this.toastTarget.classList.remove('is-open');
            this.toastTarget.textContent = '';
        }
        this.element.querySelectorAll('.lmb-drag-ghost').forEach((g) => g.remove());
        this.element.classList.remove('is-compact');
        if (this.hasCompactBtnTarget) {
            this.compactBtnTarget.classList.remove('is-active');
            this.compactBtnTarget.setAttribute('aria-pressed', 'false');
        }
        if (this.hasSelectModeBtnTarget) {
            this.selectModeBtnTarget.classList.remove('is-active');
            this.selectModeBtnTarget.setAttribute('aria-pressed', 'false');
        }
    }

    disconnect() {
        if (this.hostForm) {
            this.hostForm.removeEventListener('submit', this.boundFormSubmit, true);
            this.hostForm = null;
        }
        if (this.hasTreeRootTarget) {
            if (this.boundTreeClick) {
                this.treeRootTarget.removeEventListener('click', this.boundTreeClick);
            }
            if (this.boundTreeChange) {
                this.treeRootTarget.removeEventListener('change', this.boundTreeChange);
            }
            if (this.boundTreePointerDown) {
                this.treeRootTarget.removeEventListener('pointerdown', this.boundTreePointerDown);
            }
            if (this.boundTreeContextMenu) {
                this.treeRootTarget.removeEventListener('contextmenu', this.boundTreeContextMenu);
            }
        }
        this.element.removeEventListener('keydown', this.boundElementKeyDown);
        document.removeEventListener('keydown', this.boundKeyDown);
        document.removeEventListener('click', this.boundDocumentClick);
        if (this.boundBeforeCache) {
            document.removeEventListener('turbo:before-cache', this.boundBeforeCache);
        }
        window.removeEventListener('beforeunload', this.boundBeforeUnload);
        window.removeEventListener('blur', this.boundWindowBlur);
        this.cleanupTransientDom();
        window.removeEventListener('pointermove', this.boundPointerMove);
        window.removeEventListener('pointerup', this.boundPointerUp);
        window.removeEventListener('pointercancel', this.boundPointerCancel);
        this.unbindContextDismissListeners();
        clearTimeout(this.toastTimer);
        clearTimeout(this.highlightTimer);
        clearTimeout(this.iconSearchTimer);
        clearTimeout(this.iconPreviewTimer);
        clearTimeout(this.filterTimer);
        clearTimeout(this.draftSyncTimer);
        if (this.focusRafId !== null) {
            cancelAnimationFrame(this.focusRafId);
            this.focusRafId = null;
        }
        if (this.iconAbortController) {
            this.iconAbortController.abort();
            this.iconAbortController = null;
        }
        if (this.iconPreviewAbortController) {
            this.iconPreviewAbortController.abort();
            this.iconPreviewAbortController = null;
        }
        if (this.localeAbortController) {
            this.localeAbortController.abort();
            this.localeAbortController = null;
        }
        if (this.menuAbortController) {
            this.menuAbortController.abort();
            this.menuAbortController = null;
        }
        if (this.revisionsAbortController) {
            this.revisionsAbortController.abort();
            this.revisionsAbortController = null;
        }
        if (this.saveAbortController) {
            this.saveAbortController.abort();
            this.saveAbortController = null;
        }
        if (this.createMenuAbortController) {
            this.createMenuAbortController.abort();
            this.createMenuAbortController = null;
        }
        if (this.updateMenuAbortController) {
            this.updateMenuAbortController.abort();
            this.updateMenuAbortController = null;
        }
        if (this.deleteMenuAbortController) {
            this.deleteMenuAbortController.abort();
            this.deleteMenuAbortController = null;
        }
        this.abortPendingClone();
        this.activeAbortControllers.forEach((ctrl) => ctrl.abort());
        this.activeAbortControllers.clear();
        if (this.pendingFmCleanups) {
            this.pendingFmCleanups.forEach((fn) => fn());
            this.pendingFmCleanups.clear();
        }
        this.inFlightDetachIds.clear();
        this.inFlightSubtrees.clear();
        this.inFlightIconLocks.clear();
        this.stopAutoScroll();
        if (this.dragRafId !== null) {
            cancelAnimationFrame(this.dragRafId);
            this.dragRafId = null;
        }
        this.lastPointerEvent = null;
        this.lastModalTriggerEl = null;
        Object.values(this.searchTimers).forEach((t) => clearTimeout(t));
        Object.values(this.abortControllers).forEach((ctrl) => ctrl?.abort());
    }

    /* ---------------- Translation Helper ---------------- */
    confirmAction(message) {
        return typeof window !== 'undefined' && typeof window.confirm === 'function'
            ? Boolean(window.confirm(message))
            : false;
    }

    t(key, fallback) {
        return (this.translationsValue && this.translationsValue[key]) || fallback;
    }

    /* ---------------- Sources (Lazy-Load + Paginated Search) ---------------- */
    initSources() {
        if (!this.hasSourcesMountTarget) {
            return;
        }

        const sources = this.sourcesValue || [];
        sources.forEach((src) => {
            this.sourceState[src.key] = {
                loaded: false,
                page: 1,
                hasMore: false,
                total: null,
                query: '',
                items: [],
                itemsById: new Map(),
                selected: new Map(),
            };
        });

        this.sourcesMountTarget.innerHTML = sources.map((src) => `
            <div class="lmb-source-item" data-source="${this.escapeAttr(src.key)}">
                <button class="lmb-source-trigger" type="button" aria-expanded="false" data-action="click->liveux--menu-builder#toggleSource">
                    <span class="lmb-source-trigger-left">
                        <span class="lmb-source-dot" style="background:${this.sanitizeColor(src.badgeColor)}"></span>
                        <span class="lmb-source-label">${this.escapeHtml(src.label)}</span>
                    </span>
                    <span class="lmb-source-trigger-right">
                        <span class="lmb-source-count" data-source-count="${this.escapeAttr(src.key)}" hidden></span>
                        <svg class="lmb-source-chevron" width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><path d="m6 9 6 6 6-6"/></svg>
                    </span>
                </button>
                <div class="lmb-source-body">
                    ${src.searchable ? `<input class="lmb-input" type="search" aria-label="${this.escapeAttr(src.label)}" placeholder="${this.escapeAttr(this.t('search_placeholder', 'Ara...'))}" data-source-search="${this.escapeAttr(src.key)}" />` : ''}
                    <div class="lmb-source-meta" data-source-meta="${this.escapeAttr(src.key)}" hidden></div>
                    <div class="lmb-entity-list" data-source-list="${this.escapeAttr(src.key)}">
                        <div class="lmb-loading-box">${this.escapeHtml(this.t('loading', 'Yükleniyor...'))}</div>
                    </div>
                    <div class="lmb-source-actions">
                        <button class="lmb-btn lmb-btn-sm lmb-btn-primary" style="flex:1;" type="button" data-add-selected="${this.escapeAttr(src.key)}" disabled>
                            ${this.escapeHtml(this.t('add_selected', 'Seçilenleri Ekle'))} (0)
                        </button>
                        <button class="lmb-btn lmb-btn-sm lmb-btn-ghost" type="button" data-clear-selected="${this.escapeAttr(src.key)}" style="display:none;" aria-label="${this.escapeAttr(this.t('cancel', 'Temizle'))}">${this.svgIcon('x', 13)}</button>
                    </div>
                    ${src.dynamic ? `
                        <button class="lmb-btn lmb-btn-sm lmb-btn-dynamic" type="button" data-add-dynamic-root="${this.escapeAttr(src.key)}">
                            ${this.svgIcon('zap', 12)} ${this.escapeHtml(this.t('add_dynamic', 'Canlı (Otomatik) Ekle'))}
                        </button>
                    ` : ''}
                </div>
            </div>
        `).join('');

        this.sourcesMountTarget.querySelectorAll('[data-source-search]').forEach((input) => {
            input.addEventListener('input', () => {
                const key = input.dataset.sourceSearch;
                clearTimeout(this.searchTimers[key]);
                this.searchTimers[key] = setTimeout(() => {
                    this.sourceState[key].query = input.value;
                    this.fetchSourcePage(key, 1, false);
                }, 280);
            });
        });

        this.sourcesMountTarget.querySelectorAll('[data-add-selected]').forEach((btn) => {
            btn.addEventListener('click', () => this.addSelectedFromSource(btn.dataset.addSelected));
        });

        this.sourcesMountTarget.querySelectorAll('[data-clear-selected]').forEach((btn) => {
            btn.addEventListener('click', () => {
                const key = btn.dataset.clearSelected;
                this.sourceState[key].selected.clear();
                this.renderSourceList(key);
            });
        });

        this.sourcesMountTarget.querySelectorAll('[data-add-dynamic-root]').forEach((btn) => {
            btn.addEventListener('click', () => this.addDynamicRootFromSource(btn.dataset.addDynamicRoot));
        });
    }

    toggleSource(event) {
        const item = event.currentTarget.closest('.lmb-source-item');
        if (!item) {
            return;
        }
        const key = item.dataset.source;
        const wasOpen = item.classList.contains('is-open');
        this.element.querySelectorAll('.lmb-source-item').forEach((el) => {
            el.classList.remove('is-open');
            el.querySelector('.lmb-source-trigger')?.setAttribute('aria-expanded', 'false');
        });
        if (!wasOpen) {
            item.classList.add('is-open');
            item.querySelector('.lmb-source-trigger')?.setAttribute('aria-expanded', 'true');
            if (key && this.sourceState[key] && !this.sourceState[key].loaded) {
                this.fetchSourcePage(key, 1, false);
            }
        }
    }

    async fetchSourcePage(key, page, append) {
        if (!this.sourceUrlTemplateValue) {
            return;
        }

        const st = this.sourceState[key];
        if (!st) {
            return;
        }
        if (this.abortControllers[key]) {
            this.abortControllers[key].abort();
        }
        const ctrl = new AbortController();
        this.abortControllers[key] = ctrl;

        const safeKey = this.escapeSelector(key);
        const listEl = this.element.querySelector(`[data-source-list="${safeKey}"]`);
        if (!append && listEl) {
            listEl.innerHTML = `<div class="lmb-loading-box">${this.escapeHtml(this.t('loading', 'Yükleniyor...'))}</div>`;
        }

        const baseUrl = this.sourceUrlTemplateValue.replace('__SOURCE__', encodeURIComponent(key));
        const sep = baseUrl.includes('?') ? '&' : '?';
        const url = this.resolveSameOriginApiUrl(`${baseUrl}${sep}q=${encodeURIComponent(st.query)}&page=${page}&limit=20`);

        try {
            if (!url) {
                throw new Error('Blocked unsafe API URL');
            }
            const response = await fetch(url, {
                headers: { Accept: 'application/json', 'X-Requested-With': 'XMLHttpRequest' },
                signal: ctrl.signal,
            });
            if (!response.ok) {
                throw new Error('HTTP ' + response.status);
            }
            const data = await response.json();
            if (!this.element.isConnected || this.abortControllers[key] !== ctrl) {
                return;
            }
            st.loaded = true;
            st.page = data.page || page;
            st.hasMore = Boolean(data.hasMore);
            st.total = typeof data.total === 'number' ? data.total : (append ? st.total : null);
            const incoming = Array.isArray(data.items) ? data.items : [];
            if (!st.itemsById) {
                st.itemsById = new Map();
            }
            if (append) {
                const appendedItems = [];
                incoming.forEach((it) => {
                    const entityKey = String(it?.entityId ?? '');
                    if (!st.itemsById.has(entityKey)) {
                        st.items.push(it);
                        appendedItems.push(it);
                    }
                    st.itemsById.set(entityKey, it);
                });
                if (listEl && listEl.querySelector('.lmb-entity-row')) {
                    this.appendSourceItems(key, appendedItems);
                } else {
                    this.renderSourceList(key);
                }
            } else {
                st.items = incoming;
                st.itemsById.clear();
                incoming.forEach((it) => {
                    st.itemsById.set(String(it?.entityId ?? ''), it);
                });
                this.renderSourceList(key);
            }
        } catch (err) {
            if (err?.name === 'AbortError' || !this.element.isConnected || this.abortControllers[key] !== ctrl) {
                return;
            }
            if (append) {
                this.showToast(this.t('load_error', 'Yükleme başarısız'));
                this.renderSourceList(key);
            } else {
                st.loaded = false;
                st.page = 1;
                st.hasMore = false;
                st.total = null;
                st.items = [];
                if (st.itemsById) {
                    st.itemsById.clear();
                }
                this.updateSourceMeta(key);
                if (listEl) {
                    listEl.innerHTML = `<div class="lmb-loading-box">${this.escapeHtml(this.t('load_error', 'Yükleme başarısız'))}</div>`;
                }
            }
        } finally {
            if (this.abortControllers[key] === ctrl) {
                this.abortControllers[key] = null;
            }
        }
    }

    updateSourceMeta(key) {
        const st = this.sourceState[key];
        if (!st) {
            return;
        }
        const safeKey = this.escapeSelector(key);
        const metaEl = this.element.querySelector(`[data-source-meta="${safeKey}"]`);
        const countBadge = this.element.querySelector(`[data-source-count="${safeKey}"]`);
        const addBtn = this.element.querySelector(`[data-add-selected="${safeKey}"]`);
        const clearBtn = this.element.querySelector(`[data-clear-selected="${safeKey}"]`);

        const formatCount = (n) => Number(n).toLocaleString();
        const exactTotal = typeof st.total === 'number'
            ? st.total
            : (st.loaded && !st.hasMore ? st.items.length : null);

        if (countBadge) {
            if (exactTotal !== null) {
                countBadge.textContent = formatCount(exactTotal);
                countBadge.hidden = false;
            } else {
                countBadge.textContent = '';
                countBadge.hidden = true;
            }
        }

        if (metaEl) {
            const isSearching = (st.query || '').trim() !== '';
            const selectedCount = st.selected.size;
            if (!isSearching && selectedCount === 0) {
                metaEl.hidden = true;
                metaEl.innerHTML = '';
            } else {
                metaEl.hidden = false;
                let leftHtml = '';
                if (isSearching) {
                    const countText = exactTotal !== null
                        ? (st.items.length < exactTotal ? `${formatCount(st.items.length)} / ${formatCount(exactTotal)}` : formatCount(exactTotal))
                        : formatCount(st.items.length);
                    leftHtml = `<span class="lmb-source-meta-count">${this.escapeHtml(countText)} ${this.escapeHtml(this.t('records_shown', 'kayıt'))}</span>`;
                }
                const rightHtml = selectedCount > 0
                    ? `<span class="lmb-source-selected-pill">${formatCount(selectedCount)} ${this.escapeHtml(this.t('selected_count', 'seçildi'))}</span>`
                    : '';
                metaEl.innerHTML = leftHtml + rightHtml;
            }
        }

        if (addBtn) {
            addBtn.textContent = `${this.t('add_selected', 'Seçilenleri Ekle')} (${st.selected.size})`;
            addBtn.disabled = st.selected.size === 0;
        }
        if (clearBtn) {
            clearBtn.style.display = st.selected.size > 0 ? '' : 'none';
        }
    }

    renderSourceRowHtml(key, it, checked, isHierarchical, inMenuSet) {
        const entityKey = String(it?.entityId ?? '');
        const inMenu = inMenuSet.has(`${key}::${entityKey}`);
        return `
            <div class="lmb-entity-row ${checked ? 'is-selected' : ''}">
                <label>
                    <input type="checkbox" data-entity-id="${this.escapeAttr(entityKey)}" ${checked ? 'checked' : ''} />
                    <span class="lmb-entity-text">
                        <span class="lmb-entity-name-row">
                            <span class="lmb-entity-name" title="${this.escapeAttr(it.label)}">${this.escapeHtml(it.label)}</span>
                            ${inMenu ? `<span class="lmb-in-menu-pill">${this.svgIcon('check', 10)} ${this.escapeHtml(this.t('in_menu', 'Menüde'))}</span>` : ''}
                        </span>
                        ${it.subtitle ? `<span class="lmb-entity-sub">${this.escapeHtml(it.subtitle)}</span>` : ''}
                    </span>
                </label>
                <div class="lmb-entity-row-actions">
                    ${isHierarchical ? `<button class="lmb-btn lmb-btn-icon lmb-btn-ghost" type="button" data-add-subtree="${this.escapeAttr(entityKey)}" title="${this.escapeAttr(this.t('add_with_children', 'Alt öğeleriyle birlikte ekle'))}" aria-label="${this.escapeAttr(this.t('add_with_children', 'Alt öğeleriyle birlikte ekle'))}">${this.svgIcon('git-branch', 13)}</button>` : ''}
                    <button class="lmb-btn lmb-btn-icon lmb-btn-ghost" type="button" data-quick-add="${this.escapeAttr(entityKey)}" title="${this.escapeAttr(this.t('add_to_menu', 'Menüye Ekle'))}" aria-label="${this.escapeAttr(this.t('add_to_menu', 'Menüye Ekle'))}">+</button>
                </div>
            </div>
        `;
    }

    renderSourceLoadMoreHtml(key, st, exactTotal) {
        if (!st.hasMore) {
            return '';
        }
        const formatCount = (n) => Number(n).toLocaleString();
        const loadMoreProgress = exactTotal !== null
            ? `<span class="lmb-load-more-count">${this.escapeHtml(`${formatCount(st.items.length)} / ${formatCount(exactTotal)}`)}</span>`
            : '';
        return `<button class="lmb-load-more" type="button" data-load-more="${this.escapeAttr(key)}"><span>${this.escapeHtml(this.t('load_more', 'Daha fazla yükle'))}</span>${loadMoreProgress}</button>`;
    }

    bindSourceListDelegation(key, listEl) {
        if (!listEl || listEl._lmbDelegated === this) {
            return;
        }
        listEl._lmbDelegated = this;

        listEl.addEventListener('change', (e) => {
            const cb = e.target?.closest?.('input[type="checkbox"][data-entity-id]');
            if (!cb || !listEl.contains(cb)) {
                return;
            }
            const st = this.sourceState[key];
            if (!st) {
                return;
            }
            const targetId = cb.dataset.entityId;
            const item = st.itemsById?.get(targetId) || st.items.find((x) => String(x.entityId ?? '') === targetId);
            if (!item) {
                return;
            }
            if (cb.checked) {
                st.selected.set(targetId, item);
            } else {
                st.selected.delete(targetId);
            }
            const row = cb.closest('.lmb-entity-row');
            if (row) {
                row.classList.toggle('is-selected', cb.checked);
            }
            this.updateSourceMeta(key);
        });

        listEl.addEventListener('click', (e) => {
            const quickBtn = e.target?.closest?.('[data-quick-add]');
            if (quickBtn && listEl.contains(quickBtn)) {
                e.stopPropagation();
                const st = this.sourceState[key];
                if (!st) {
                    return;
                }
                const targetId = quickBtn.dataset.quickAdd;
                const item = st.itemsById?.get(targetId) || st.items.find((x) => String(x.entityId ?? '') === targetId);
                if (!item) {
                    return;
                }
                const node = this.createNodeFromSourceItem(key, targetId, item);
                if (!this.canInsertNodes([node])) {
                    this.showToast(this.t('max_depth_reached', 'Maksimum derinlik sınırı'));
                    return;
                }
                this.pushHistory();
                this.insertNodes([node]);
                this.renderTree();
                this.highlightMovedNode(node.id);
                this.showToast(`"${node.label}" ${this.t('added', 'eklendi')}`);
                return;
            }

            const subtreeBtn = e.target?.closest?.('[data-add-subtree]');
            if (subtreeBtn && listEl.contains(subtreeBtn)) {
                e.stopPropagation();
                this.addSubtreeFromSource(key, subtreeBtn.dataset.addSubtree, subtreeBtn);
                return;
            }

            const moreBtn = e.target?.closest?.('[data-load-more]');
            if (moreBtn && listEl.contains(moreBtn)) {
                const st = this.sourceState[key];
                if (!st || moreBtn.disabled) {
                    return;
                }
                moreBtn.disabled = true;
                moreBtn.textContent = this.t('loading', 'Yükleniyor...');
                this.fetchSourcePage(key, st.page + 1, true);
            }
        });
    }

    appendSourceItems(key, incomingItems) {
        const st = this.sourceState[key];
        if (!st) {
            return;
        }
        const safeKey = this.escapeSelector(key);
        const listEl = this.element.querySelector(`[data-source-list="${safeKey}"]`);
        if (!listEl) {
            return;
        }
        this.bindSourceListDelegation(key, listEl);
        this.updateSourceMeta(key);

        const srcMeta = this.sourceMap.get(key);
        const isHierarchical = Boolean(srcMeta?.hierarchical && this.subtreeUrlTemplateValue);
        const inMenuSet = this.getInMenuEntitySet();
        const exactTotal = typeof st.total === 'number'
            ? st.total
            : (st.loaded && !st.hasMore ? st.items.length : null);

        const rowsHtml = incomingItems.map((it) => {
            const entityKey = String(it?.entityId ?? '');
            return this.renderSourceRowHtml(key, it, st.selected.has(entityKey), isHierarchical, inMenuSet);
        }).join('');

        const existingMoreBtn = listEl.querySelector('[data-load-more]');
        if (existingMoreBtn) {
            if (rowsHtml) {
                existingMoreBtn.insertAdjacentHTML('beforebegin', rowsHtml);
            }
            if (st.hasMore) {
                existingMoreBtn.outerHTML = this.renderSourceLoadMoreHtml(key, st, exactTotal);
            } else {
                existingMoreBtn.remove();
            }
        } else {
            const nextHtml = rowsHtml + this.renderSourceLoadMoreHtml(key, st, exactTotal);
            if (nextHtml) {
                listEl.insertAdjacentHTML('beforeend', nextHtml);
            }
        }
    }

    renderSourceList(key, precomputedInMenuSet = null) {
        const st = this.sourceState[key];
        if (!st) {
            return;
        }
        const safeKey = this.escapeSelector(key);
        const listEl = this.element.querySelector(`[data-source-list="${safeKey}"]`);
        if (!listEl) {
            return;
        }

        if (!st.itemsById || st.itemsById.size !== st.items.length) {
            st.itemsById = new Map();
            st.items.forEach((it) => {
                st.itemsById.set(String(it?.entityId ?? ''), it);
            });
        }

        this.bindSourceListDelegation(key, listEl);

        const prevScrollTop = listEl.scrollTop;
        const srcMeta = this.sourceMap.get(key);
        const isHierarchical = Boolean(srcMeta?.hierarchical && this.subtreeUrlTemplateValue);
        const inMenuSet = precomputedInMenuSet || this.getInMenuEntitySet();

        const exactTotal = typeof st.total === 'number'
            ? st.total
            : (st.loaded && !st.hasMore ? st.items.length : null);

        this.updateSourceMeta(key);

        if (!st.items.length) {
            listEl.innerHTML = `<div class="lmb-loading-box">${this.escapeHtml(this.t('no_results', 'Sonuç bulunamadı'))}</div>`;
            return;
        }

        listEl.innerHTML = st.items.map((it) => {
            const entityKey = String(it?.entityId ?? '');
            return this.renderSourceRowHtml(key, it, st.selected.has(entityKey), isHierarchical, inMenuSet);
        }).join('') + this.renderSourceLoadMoreHtml(key, st, exactTotal);

        listEl.scrollTop = prevScrollTop;
    }

    refreshLoadedSources(force = false) {
        const loadedKeys = Object.keys(this.sourceState).filter((key) => this.sourceState[key].loaded);
        if (!loadedKeys.length) {
            return;
        }
        const inMenuSet = this.getInMenuEntitySet();
        const sig = `${loadedKeys.join(',')}|${Array.from(inMenuSet).sort().join('\0')}`;
        if (!force && this.lastInMenuSig === sig) {
            return;
        }
        this.lastInMenuSig = sig;
        loadedKeys.forEach((key) => {
            this.renderSourceList(key, inMenuSet);
        });
    }

    getInMenuEntitySet() {
        const set = new Set();
        const walk = (nodes) => {
            nodes.forEach((n) => {
                if (n.entityId !== null && n.entityId !== undefined && n.entityId !== '') {
                    set.add(`${n.type}::${n.entityId}`);
                }
                if (Array.isArray(n.children) && n.children.length) {
                    walk(n.children);
                }
            });
        };
        walk(this.items);
        return set;
    }

    async addSubtreeFromSource(key, entityId, triggerBtn = null) {
        const flightKey = `${key}::${entityId}`;
        if (!this.subtreeUrlTemplateValue || !entityId || this.inFlightSubtrees.has(flightKey)) {
            return;
        }
        const remainingForTarget = this.getRemainingDepthForInsertTarget();
        if (remainingForTarget < 1) {
            this.showToast(this.t('max_depth_reached', 'Maksimum derinlik sınırı'));
            return;
        }

        const startCode = this.codeValue;
        const startLocale = this.localeValue;
        const epochAtStart = this.menuContextEpoch || 0;
        const controller = this.trackAbortController();
        this.inFlightSubtrees.add(flightKey);
        if (triggerBtn) {
            triggerBtn.disabled = true;
        }
        const url = this.subtreeUrlTemplateValue
            .replace('__SOURCE__', encodeURIComponent(key))
            .replace('__ID__', encodeURIComponent(entityId));
        const sep = url.includes('?') ? '&' : '?';
        const fetchUrl = this.resolveSameOriginApiUrl(`${url}${sep}maxDepth=${remainingForTarget}`);

        try {
            if (!fetchUrl) {
                throw new Error('Blocked unsafe API URL');
            }
            const response = await fetch(fetchUrl, {
                headers: { Accept: 'application/json', 'X-Requested-With': 'XMLHttpRequest' },
                signal: controller.signal,
            });
            if (!response.ok) {
                throw new Error('HTTP ' + response.status);
            }
            const data = await response.json();
            if (!this.element.isConnected || this.codeValue !== startCode || this.localeValue !== startLocale || (this.menuContextEpoch || 0) !== epochAtStart) {
                return;
            }
            this.ingestServerIconMeta(data);
            const fetched = Array.isArray(data.items) ? this.sanitizeImportedTree(data.items, remainingForTarget, MAX_SERVER_NODES) : [];
            if (!fetched.length) {
                this.showToast(this.t('no_results', 'Sonuç bulunamadı'));
                return;
            }
            if (!this.canInsertNodes(fetched)) {
                this.showToast(this.t('max_depth_reached', 'Maksimum derinlik sınırı'));
                return;
            }
            this.pushHistory();
            fetched.forEach((node) => this.reassignIds(node));
            this.insertNodes(fetched);
            const totalAdded = this.countNodes(fetched);
            this.renderTree();
            this.showToast(`${totalAdded} ${this.t('items_added', 'öğe eklendi')}`);
        } catch (err) {
            if (err?.name === 'AbortError' || !this.element.isConnected || this.codeValue !== startCode || this.localeValue !== startLocale || (this.menuContextEpoch || 0) !== epochAtStart) {
                return;
            }
            this.showToast(this.t('load_error', 'Yükleme başarısız oldu'));
        } finally {
            this.releaseAbortController(controller);
            this.inFlightSubtrees.delete(flightKey);
            if (triggerBtn && triggerBtn.isConnected) {
                triggerBtn.disabled = false;
            }
        }
    }

    addDynamicRootFromSource(key) {
        const srcMeta = this.sourceMap.get(key);
        if (!srcMeta) {
            return;
        }
        const node = this.createNode({
            type: key,
            entityId: null,
            label: srcMeta.label,
            url: '#',
            dynamic: true,
        });
        if (!this.canInsertNodes([node])) {
            this.showToast(this.t('max_depth_reached', 'Maksimum derinlik sınırı'));
            return;
        }
        this.pushHistory();
        this.insertNodes([node]);
        this.renderTree();
        this.highlightMovedNode(node.id);
        this.showToast(`"${node.label}" (${this.t('dynamic_badge', 'Canlı')}) ${this.t('added', 'eklendi')}`);
    }

    async detachDynamicNode(id, triggerBtn = null) {
        if (!this.dynamicUrlTemplateValue || this.inFlightDetachIds.has(id)) {
            return;
        }
        const initialCtx = this.findNodeContext(id);
        if (!initialCtx) {
            return;
        }
        const remainingDepth = this.maxDepthValue - initialCtx.depth;
        if (remainingDepth < 1) {
            this.showToast(this.t('max_depth_reached', 'Maksimum derinlik sınırı'));
            return;
        }

        const startCode = this.codeValue;
        const startLocale = this.localeValue;
        const epochAtStart = this.menuContextEpoch || 0;
        const controller = this.trackAbortController();
        this.inFlightDetachIds.add(id);
        if (triggerBtn) {
            triggerBtn.disabled = true;
        }
        const baseUrl = this.dynamicUrlTemplateValue.replace('__SOURCE__', encodeURIComponent(initialCtx.node.type));
        const sep = baseUrl.includes('?') ? '&' : '?';
        const parentParam = initialCtx.node.entityId !== null && initialCtx.node.entityId !== undefined && initialCtx.node.entityId !== ''
            ? `&parentId=${encodeURIComponent(initialCtx.node.entityId)}`
            : '';
        const fetchUrl = this.resolveSameOriginApiUrl(`${baseUrl}${sep}maxDepth=${remainingDepth}${parentParam}`);
        try {
            if (!fetchUrl) {
                throw new Error('Blocked unsafe API URL');
            }
            const response = await fetch(fetchUrl, {
                headers: { Accept: 'application/json', 'X-Requested-With': 'XMLHttpRequest' },
                signal: controller.signal,
            });
            if (!response.ok) {
                throw new Error('HTTP ' + response.status);
            }
            const data = await response.json();
            if (!this.element.isConnected || this.codeValue !== startCode || this.localeValue !== startLocale || (this.menuContextEpoch || 0) !== epochAtStart) {
                return;
            }
            this.ingestServerIconMeta(data);
            const ctx = this.findNodeContext(id);
            if (!ctx || !ctx.node.dynamic) {
                return;
            }
            const currentRemaining = this.maxDepthValue - ctx.depth;
            if (currentRemaining < 1) {
                this.showToast(this.t('max_depth_reached', 'Maksimum derinlik sınırı'));
                return;
            }
            const fetched = Array.isArray(data.items) ? this.sanitizeImportedTree(data.items, currentRemaining, MAX_SERVER_NODES) : [];
            this.pushHistory();
            fetched.forEach((n) => this.reassignIds(n));
            ctx.node.dynamic = false;
            ctx.node.children = [...fetched, ...(ctx.node.children || [])];
            this.collapsedIds.delete(ctx.node.id);
            this.renderTree();
            this.restoreTreeFocus(id, `[data-editor-for="${this.escapeSelector(id)}"] [data-field="label"]`);
            this.showToast(this.t('detached_toast', 'Canlı menü statik öğelere dönüştürüldü'));
        } catch (err) {
            if (err?.name === 'AbortError' || !this.element.isConnected || this.codeValue !== startCode || this.localeValue !== startLocale || (this.menuContextEpoch || 0) !== epochAtStart) {
                return;
            }
            this.showToast(this.t('load_error', 'Yükleme başarısız oldu'));
        } finally {
            this.releaseAbortController(controller);
            this.inFlightDetachIds.delete(id);
            if (triggerBtn && triggerBtn.isConnected) {
                triggerBtn.disabled = false;
            }
        }
    }

    addSelectedFromSource(key) {
        const st = this.sourceState[key];
        if (!st || !st.selected.size) {
            return;
        }
        const count = st.selected.size;
        const created = [];
        st.selected.forEach((item, entityKey) => {
            created.push(this.createNodeFromSourceItem(key, entityKey, item));
        });
        if (!this.canInsertNodes(created)) {
            this.showToast(this.t('max_depth_reached', 'Maksimum derinlik sınırı'));
            return;
        }
        this.pushHistory();
        this.insertNodes(created);
        st.selected.clear();
        this.lastInMenuSig = null;
        this.renderTree();
        this.showToast(`${count} ${this.t('items_added', 'öğe eklendi')}`);
    }

    /* ---------------- Custom Link Box (Form-Safe, No Nested <form>) ---------------- */
    addCustomLink(event) {
        if (event) {
            event.preventDefault();
        }
        const box = this.hasCustomLinkBoxTarget
            ? this.customLinkBoxTarget
            : event?.currentTarget?.closest?.('[data-liveux--menu-builder-target="customLinkBox"]');
        if (!box) {
            return;
        }
        const labelInput = box.querySelector('[data-custom-field="label"]');
        const urlInput = box.querySelector('[data-custom-field="url"]');
        const targetSelect = box.querySelector('[data-custom-field="target"]');

        const label = String(labelInput?.value || '').replace(/[\x00-\x1F\x7F]+/g, '').trim().slice(0, 255);
        const url = String(urlInput?.value || '').trim().slice(0, 2048);
        const target = ALLOWED_TARGETS.has(String(targetSelect?.value || '_self')) ? String(targetSelect.value) : '_self';
        if (!label) {
            labelInput?.focus();
            return;
        }
        if (url !== '' && !this.isSafeUrl(url)) {
            this.showToast(this.t('unsafe_url', 'Geçersiz URL protokolü'));
            urlInput?.focus();
            return;
        }
        const node = this.createNode({ type: 'custom', label, url: url || '#', target });
        if (!this.canInsertNodes([node])) {
            this.showToast(this.t('max_depth_reached', 'Maksimum derinlik sınırı'));
            return;
        }
        this.pushHistory();
        this.insertNodes([node]);
        if (labelInput) {
            labelInput.value = '';
        }
        if (urlInput) {
            urlInput.value = '/';
        }
        if (targetSelect) {
            targetSelect.value = '_self';
        }
        this.renderTree();
        this.highlightMovedNode(node.id);
        this.showToast(`"${label}" ${this.t('added', 'eklendi')}`);
    }

    addHeading() {
        const node = this.createNode({
            type: 'heading',
            label: this.t('add_heading', 'Grup Başlığı'),
            url: '',
        });
        if (!this.canInsertNodes([node])) {
            this.showToast(this.t('max_depth_reached', 'Maksimum derinlik sınırı'));
            return;
        }
        this.flushPendingSync();
        this.pushHistory();
        this.insertNodes([node]);
        this.movingNodeId = null;
        this.closeIconPickerState();
        this.customRolesModeForId = null;
        this.openEditorId = node.id;
        this.renderTree();
        this.highlightMovedNode(node.id);
        this.showToast(`"${node.label}" ${this.t('added', 'eklendi')}`);
    }

    addDivider() {
        const node = this.createNode({
            type: 'divider',
            label: '',
            url: '',
        });
        if (!this.canInsertNodes([node])) {
            this.showToast(this.t('max_depth_reached', 'Maksimum derinlik sınırı'));
            return;
        }
        this.pushHistory();
        this.insertNodes([node]);
        this.renderTree();
        this.showToast(`${this.t('divider_label', 'Ayırıcı Çizgi')} ${this.t('added', 'eklendi')}`);
    }

    changeInsertTarget(event) {
        this.insertTarget = event.currentTarget.value || 'root:bottom';
    }

    getRemainingDepthForInsertTarget() {
        const target = this.insertTarget || 'root:bottom';
        if (target.startsWith('inside:')) {
            const ctx = this.findNodeContext(target.slice(7));
            if (ctx && ctx.node.type !== 'divider') {
                return Math.max(0, this.maxDepthValue - ctx.depth);
            }
        }
        return this.maxDepthValue;
    }

    canInsertNodes(nodes) {
        if (!nodes.length) {
            return false;
        }
        return this.getMaxListSubtreeDepth(nodes) <= this.getRemainingDepthForInsertTarget();
    }

    clearActiveFilterForInsertion() {
        if (this.searchQuery.trim() !== '' || this.activeFilter !== 'all') {
            this.searchQuery = '';
            this.activeFilter = 'all';
            if (this.hasTreeSearchInputTarget) {
                this.treeSearchInputTarget.value = '';
            }
        }
    }

    insertNodes(nodes) {
        if (!nodes.length || !this.canInsertNodes(nodes)) {
            return false;
        }
        this.clearActiveFilterForInsertion();
        const target = this.insertTarget || 'root:bottom';
        if (target === 'root:top') {
            this.items.unshift(...nodes);
            return true;
        }
        if (target.startsWith('inside:')) {
            const parentId = target.slice(7);
            const ctx = this.findNodeContext(parentId);
            if (ctx && ctx.node.type !== 'divider') {
                ctx.node.children = ctx.node.children || [];
                ctx.node.children.push(...nodes);
                this.collapsedIds.delete(ctx.node.id);
                this.expandAncestorsOf(ctx.node.id);
                return true;
            }
        }
        this.items.push(...nodes);
        return true;
    }

    renderInsertTargetOptions() {
        if (!this.hasInsertTargetSelectTarget) {
            return;
        }
        const entries = [];
        const walk = (list, depth, trail) => {
            list.forEach((n) => {
                if (n.type !== 'divider' && depth < this.maxDepthValue) {
                    entries.push([n.id, depth, String(n.label ?? ''), [...trail, String(n.label ?? '')].join(' › ')]);
                }
                if (Array.isArray(n.children) && n.children.length) {
                    walk(n.children, depth + 1, [...trail, String(n.label ?? '')]);
                }
            });
        };
        walk(this.items, 1, []);
        const sig = `${this.maxDepthValue}\x1e${entries.map((e) => `${e[0]}\x1e${e[1]}\x1e${e[2]}`).join('\x1f')}`;
        if (this.lastInsertTargetSig !== sig || this.insertTargetSelectTarget.options.length === 0) {
            this.lastInsertTargetSig = sig;
            const insidePrefix = this.t('insert_inside_prefix', 'İçine');
            const options = [
                `<option value="root:bottom">${this.escapeHtml(this.t('insert_root_bottom', 'Kök — En Alt'))}</option>`,
                `<option value="root:top">${this.escapeHtml(this.t('insert_root_top', 'Kök — En Üst'))}</option>`,
                ...entries.map(([id, depth, label, titleTrail]) => {
                    const indent = '— '.repeat(Math.max(0, depth - 1));
                    const text = `${insidePrefix}: ${indent}${label}`;
                    return `<option value="inside:${this.escapeAttr(id)}" title="${this.escapeAttr(titleTrail)}">${this.escapeHtml(text)}</option>`;
                }),
            ];
            this.insertTargetSelectTarget.innerHTML = options.join('');
        }
        const validValues = new Set(Array.from(this.insertTargetSelectTarget.options).map((o) => o.value));
        if (!validValues.has(this.insertTarget)) {
            this.insertTarget = 'root:bottom';
        }
        this.insertTargetSelectTarget.value = this.insertTarget;
    }

    /* ---------------- Tree Actions ---------------- */
    filterTree(event) {
        this.searchQuery = event.currentTarget.value || '';
        clearTimeout(this.filterTimer);
        this.filterTimer = setTimeout(() => {
            this.renderTree(false);
        }, 120);
    }

    restoreTreeFocus(preferredCardId = null, fallbackSelector = null) {
        if (!this.element.isConnected || !this.hasTreeRootTarget) {
            return;
        }
        if (fallbackSelector) {
            const exact = this.treeRootTarget.querySelector(fallbackSelector);
            if (exact && typeof exact.focus === 'function') {
                exact.focus();
                return;
            }
        }
        if (preferredCardId) {
            const card = this.treeRootTarget.querySelector(`[data-card-id="${this.escapeSelector(preferredCardId)}"]`);
            if (card && typeof card.focus === 'function') {
                card.focus();
                return;
            }
        }
        const firstCard = this.treeRootTarget.querySelector('.lmb-node-card');
        if (firstCard && typeof firstCard.focus === 'function') {
            firstCard.focus();
            return;
        }
        if (this.hasTreeSearchInputTarget && typeof this.treeSearchInputTarget.focus === 'function') {
            this.treeSearchInputTarget.focus();
        } else if (this.hasUndoBtnTarget && !this.undoBtnTarget.disabled && typeof this.undoBtnTarget.focus === 'function') {
            this.undoBtnTarget.focus();
        }
    }

    undo() {
        if (!this.history.length) {
            return;
        }
        const activeCardId = document.activeElement?.closest?.('.lmb-node-card')?.dataset?.cardId || null;
        const focusWasInTree = Boolean(this.hasTreeRootTarget && document.activeElement && this.treeRootTarget.contains(document.activeElement));
        this.cancelDrag();
        this.closeMenuSwitcher();
        this.closeContextMenu();
        this.closeMoveModal();
        this.closeUtilityModal();
        this.movingNodeId = null;
        this.closeIconPickerState();
        this.editorFieldHistoryKey = null;
        this.future.push(structuredClone(this.items));
        this.healthFuture = this.healthFuture || [];
        this.healthHistory = this.healthHistory || [];
        this.healthFuture.push(this.captureHealthSnapshot());
        this.items = this.history.pop();
        if (this.healthHistory.length) {
            this.restoreHealthSnapshot(this.healthHistory.pop());
        }
        const isClean = typeof this.cleanSnapshotJson === 'string' && JSON.stringify(this.items) === this.cleanSnapshotJson;
        this.dirty = !isClean;
        if (isClean) {
            this.clearLocalDraft();
            this.renderDraftBanner();
        }
        this.mutationSeq++;
        this.customRolesModeForId = null;
        if (this.openEditorId && !this.findNodeContext(this.openEditorId)) {
            this.openEditorId = null;
        }
        this.renderTree();
        if (focusWasInTree) {
            this.restoreTreeFocus(activeCardId);
        }
    }

    redo() {
        if (!this.future.length) {
            return;
        }
        const activeCardId = document.activeElement?.closest?.('.lmb-node-card')?.dataset?.cardId || null;
        const focusWasInTree = Boolean(this.hasTreeRootTarget && document.activeElement && this.treeRootTarget.contains(document.activeElement));
        this.cancelDrag();
        this.closeMenuSwitcher();
        this.closeContextMenu();
        this.closeMoveModal();
        this.closeUtilityModal();
        this.movingNodeId = null;
        this.closeIconPickerState();
        this.editorFieldHistoryKey = null;
        this.history.push(structuredClone(this.items));
        this.healthHistory = this.healthHistory || [];
        this.healthFuture = this.healthFuture || [];
        this.healthHistory.push(this.captureHealthSnapshot());
        this.items = this.future.pop();
        if (this.healthFuture.length) {
            this.restoreHealthSnapshot(this.healthFuture.pop());
        }
        const isClean = typeof this.cleanSnapshotJson === 'string' && JSON.stringify(this.items) === this.cleanSnapshotJson;
        this.dirty = !isClean;
        if (isClean) {
            this.clearLocalDraft();
            this.renderDraftBanner();
        }
        this.mutationSeq++;
        this.customRolesModeForId = null;
        if (this.openEditorId && !this.findNodeContext(this.openEditorId)) {
            this.openEditorId = null;
        }
        this.renderTree();
        if (focusWasInTree) {
            this.restoreTreeFocus(activeCardId);
        }
    }

    expandAll() {
        this.collapsedIds.clear();
        this.renderTree(false);
    }

    collapseAll() {
        this.collapsedIds = this.collectParentIds(this.items);
        this.renderTree(false);
    }

    toggleCompact() {
        this.compactMode = !this.compactMode;
        this.element.classList.toggle('is-compact', this.compactMode);
        if (this.hasCompactBtnTarget) {
            this.compactBtnTarget.classList.toggle('is-active', this.compactMode);
            this.compactBtnTarget.setAttribute('aria-pressed', this.compactMode ? 'true' : 'false');
        }
    }

    clearAll() {
        if (!this.items.length) {
            return;
        }
        if (!this.confirmAction(this.t('confirm_clear', 'Tüm menü öğeleri temizlensin mi?'))) {
            return;
        }
        this.pushHistory();
        this.items = [];
        this.resetTransientUiState({ clearSearch: true, clearCollapsed: true });
        this.renderTree();
        this.restoreTreeFocus();
    }

    async saveDraft() {
        await this.save(false, true);
    }

    focusFirstInvalidEditorInput() {
        const invalidInput = this.hasTreeRootTarget ? this.treeRootTarget.querySelector('.lmb-node-editor .is-invalid') : null;
        if (!invalidInput) {
            return false;
        }
        invalidInput.focus?.();
        const invalidField = invalidInput.dataset?.field || invalidInput.dataset?.extraField || '';
        const isUrlField = invalidField === 'url'
            || invalidField === 'bannerUrl'
            || invalidField === 'bannerImage'
            || invalidInput.dataset?.extraType === 'url'
            || invalidInput.dataset?.extraType === 'image';
        this.showToast(isUrlField
            ? this.t('unsafe_url', 'Geçersiz URL protokolü')
            : this.t('save_error', 'Kaydetme hatası'));
        return true;
    }

    async save(forceOverwrite = false, asDraft = false) {
        const force = forceOverwrite === true;
        const draftMode = asDraft === true;
        this.flushPendingSync();
        if (this.focusFirstInvalidEditorInput()) {
            return;
        }
        if (!this.saveUrlValue) {
            this.syncHiddenInput(false);
            return;
        }

        if (this.isSaving || this.isManagingMenu) {
            return;
        }
        if (this.localeAbortController) {
            this.localeAbortController.abort();
            this.localeAbortController = null;
        }
        if (this.menuAbortController) {
            this.menuAbortController.abort();
            this.menuAbortController = null;
        }
        this.abortPendingClone();
        this.isSaving = true;
        const seqAtStart = this.mutationSeq;
        const epochAtStart = this.menuContextEpoch || 0;
        const codeAtStart = this.codeValue;
        const localeAtStart = this.localeValue;
        const savedItemsAtStart = structuredClone(this.items);
        const savedCountAtStart = this.countNodes(savedItemsAtStart);

        if (this.hasSaveBtnTarget) {
            this.saveBtnTarget.disabled = true;
        }
        if (this.hasSaveDraftBtnTarget) {
            this.saveDraftBtnTarget.disabled = true;
        }

        const ctrl = this.trackAbortController();
        this.saveAbortController = ctrl;
        const safeSaveUrl = this.resolveSameOriginApiUrl(this.saveUrlValue);
        try {
            if (!safeSaveUrl) {
                throw new Error(this.t('unsafe_url', 'Geçersiz URL protokolü'));
            }
            const response = await fetch(safeSaveUrl, {
                method: 'POST',
                headers: {
                    'Content-Type': 'application/json',
                    Accept: 'application/json',
                    'X-Requested-With': 'XMLHttpRequest',
                    'X-CSRF-TOKEN': this.csrfTokenValue,
                },
                body: JSON.stringify({
                    code: this.codeValue,
                    name: this.menuTitle || null,
                    locale: this.localeValue || null,
                    maxDepth: this.maxDepthValue,
                    expectedVersion: this.versionValue || null,
                    forceOverwrite: force,
                    asDraft: draftMode,
                    items: this.items,
                }),
                signal: ctrl.signal,
            });

            const payload = await response.json().catch(() => ({}));
            if (
                !this.element.isConnected
                || this.saveAbortController !== ctrl
                || (this.menuContextEpoch || 0) !== epochAtStart
                || this.codeValue !== codeAtStart
                || this.localeValue !== localeAtStart
            ) {
                return;
            }
            if (response.status === 409 && payload.code === 'version_conflict' && !force) {
                this.saveAbortController = null;
                this.releaseAbortController(ctrl);
                this.isSaving = false;
                if (this.hasSaveBtnTarget) {
                    this.saveBtnTarget.disabled = false;
                }
                if (this.hasSaveDraftBtnTarget) {
                    this.saveDraftBtnTarget.disabled = false;
                }
                if (this.confirmAction(this.t('version_conflict_confirm', 'Bu menü başka bir oturumda değiştirilmiş. Yine de üzerine yazmak istiyor musunuz?'))) {
                    await this.save(true, draftMode);
                }
                return;
            }
            if (!response.ok) {
                throw new Error(payload.error || 'HTTP ' + response.status);
            }

            if (payload.version) {
                this.versionValue = payload.version;
            }
            this.hasDraftValue = Boolean(payload.hasDraft);
            this.cleanSnapshotJson = JSON.stringify(savedItemsAtStart);
            if (this.mutationSeq === seqAtStart) {
                this.dirty = false;
                this.clearLocalDraft();
                this.renderDraftBanner();
                let brokenChanged = false;
                if (Array.isArray(payload.brokenIds)) {
                    const nextBroken = new Set(payload.brokenIds.map(String));
                    brokenChanged = nextBroken.size !== this.brokenIds.size
                        || Array.from(nextBroken).some((id) => !this.brokenIds.has(id));
                    this.brokenIds = nextBroken;
                }
                if (payload.staleLabels && typeof payload.staleLabels === 'object' && !Array.isArray(payload.staleLabels)) {
                    this.staleLabels = payload.staleLabels;
                }
                if (brokenChanged) {
                    this.renderTree(false);
                } else {
                    this.renderBrokenBanner();
                    this.renderStaleBanner();
                    this.renderFilterPills();
                }
            }
            const currentLoc = this.getEffectiveLocaleKey();
            this.localeSummaries.forEach((s) => {
                if (s.locale === currentLoc) {
                    s.savedItemCount = savedCountAtStart;
                    s.itemCount = savedCountAtStart;
                    s.hasDraft = this.hasDraftValue;
                }
            });
            if (Array.isArray(payload.availableMenus)) {
                this.availableMenus = payload.availableMenus;
            }
            const savedHealth = {
                brokenIds: Array.isArray(payload.brokenIds) ? payload.brokenIds.map(String) : undefined,
                staleLabels: payload.staleLabels && typeof payload.staleLabels === 'object' && !Array.isArray(payload.staleLabels)
                    ? payload.staleLabels
                    : undefined,
            };
            this.syncCurrentMenuInCatalog(savedCountAtStart);
            this.syncDomValuesSnapshot(savedItemsAtStart, savedHealth);
            this.renderMenuBar();
            this.renderServerDraftBanner();
            this.renderLocaleBar();
            this.updateMetaUI();
            this.showToast(draftMode
                ? this.t('draft_saved_toast', 'Taslak kaydedildi (canlı menü değişmedi)')
                : this.t('saved', 'Menü kaydedildi'));
            this.dispatch('saved', { detail: { code: this.codeValue, asDraft: draftMode, items: savedItemsAtStart } });
        } catch (err) {
            if (
                err?.name !== 'AbortError'
                && this.element.isConnected
                && this.saveAbortController === ctrl
                && (this.menuContextEpoch || 0) === epochAtStart
                && this.codeValue === codeAtStart
                && this.localeValue === localeAtStart
            ) {
                this.showToast(err.message || this.t('save_error', 'Kaydetme hatası'));
            }
        } finally {
            this.releaseAbortController(ctrl);
            if (this.saveAbortController === ctrl) {
                this.saveAbortController = null;
                this.isSaving = false;
                if (this.hasSaveBtnTarget) {
                    this.saveBtnTarget.disabled = false;
                }
                if (this.hasSaveDraftBtnTarget) {
                    this.saveDraftBtnTarget.disabled = false;
                }
            }
        }
    }

    async discardServerDraft(forceOverwrite = false) {
        const force = forceOverwrite === true;
        if (!this.saveUrlValue || this.isSaving || this.isManagingMenu) {
            return;
        }
        if (!force && !this.confirmAction(this.t('discard_server_draft_confirm', 'Yayınlanmamış sunucu taslağı iptal edilip canlı menü geri yüklensin mi?'))) {
            return;
        }
        clearTimeout(this.draftSyncTimer);
        this.draftSyncTimer = null;
        if (this.localeAbortController) {
            this.localeAbortController.abort();
            this.localeAbortController = null;
        }
        if (this.menuAbortController) {
            this.menuAbortController.abort();
            this.menuAbortController = null;
        }
        this.abortPendingClone();
        this.isSaving = true;
        const epochAtStart = this.menuContextEpoch || 0;
        const codeAtStart = this.codeValue;
        const localeAtStart = this.localeValue;
        if (this.hasSaveBtnTarget) {
            this.saveBtnTarget.disabled = true;
        }
        if (this.hasSaveDraftBtnTarget) {
            this.saveDraftBtnTarget.disabled = true;
        }
        if (this.hasServerDraftBannerTarget) {
            this.serverDraftBannerTarget.querySelectorAll('button').forEach((b) => {
                b.disabled = true;
            });
        }

        const ctrl = this.trackAbortController();
        this.saveAbortController = ctrl;
        const safeDiscardUrl = this.resolveSameOriginApiUrl(this.saveUrlValue);
        try {
            if (!safeDiscardUrl) {
                throw new Error(this.t('unsafe_url', 'Geçersiz URL protokolü'));
            }
            const response = await fetch(safeDiscardUrl, {
                method: 'POST',
                headers: {
                    'Content-Type': 'application/json',
                    Accept: 'application/json',
                    'X-Requested-With': 'XMLHttpRequest',
                    'X-CSRF-TOKEN': this.csrfTokenValue,
                },
                body: JSON.stringify({
                    code: this.codeValue,
                    locale: this.localeValue || null,
                    discardDraft: true,
                    expectedVersion: this.versionValue || null,
                    forceOverwrite: force,
                }),
                signal: ctrl.signal,
            });
            const payload = await response.json().catch(() => ({}));
            if (
                !this.element.isConnected
                || this.saveAbortController !== ctrl
                || (this.menuContextEpoch || 0) !== epochAtStart
                || this.codeValue !== codeAtStart
                || this.localeValue !== localeAtStart
            ) {
                return;
            }
            if (response.status === 409 && payload.code === 'version_conflict' && !force) {
                this.saveAbortController = null;
                this.releaseAbortController(ctrl);
                this.isSaving = false;
                if (this.hasSaveBtnTarget) {
                    this.saveBtnTarget.disabled = false;
                }
                if (this.hasSaveDraftBtnTarget) {
                    this.saveDraftBtnTarget.disabled = false;
                }
                if (this.hasServerDraftBannerTarget) {
                    this.serverDraftBannerTarget.querySelectorAll('button').forEach((b) => {
                        b.disabled = false;
                    });
                }
                if (this.confirmAction(this.t('version_conflict_confirm', 'Bu menü başka bir sekmede veya kullanıcı tarafından güncellenmiş. Yine de üzerine yazılsın mı?'))) {
                    await this.discardServerDraft(true);
                }
                return;
            }
            if (!response.ok) {
                throw new Error(payload.error || 'HTTP ' + response.status);
            }
            if (payload.version !== undefined) {
                this.versionValue = String(payload.version || '');
            }
            if (typeof payload.name === 'string' && payload.name.trim() !== '') {
                this.menuTitle = payload.name.trim();
            }
            if (typeof payload.maxDepth === 'number' && payload.maxDepth >= 1 && payload.maxDepth <= 10) {
                this.maxDepthValue = payload.maxDepth;
            }
            this.ingestServerIconMeta(payload);
            this.hasDraftValue = false;
            this.items = this.sanitizeImportedTree(Array.isArray(payload.items) ? payload.items : [], this.maxDepthValue, MAX_SERVER_NODES);
            this.brokenIds = new Set(Array.isArray(payload.brokenIds) ? payload.brokenIds.map(String) : []);
            this.staleLabels = payload.staleLabels && typeof payload.staleLabels === 'object' && !Array.isArray(payload.staleLabels)
                ? payload.staleLabels
                : {};
            this.clearHistoryStacks();
            this.cleanSnapshotJson = JSON.stringify(this.items);
            this.dirty = false;
            this.mutationSeq++;
            this.menuContextEpoch = (this.menuContextEpoch || 0) + 1;
            this.clearLocalDraft();
            this.renderDraftBanner();
            this.resetTransientUiState({ clearSearch: true, clearCollapsed: true });
            this.lastInsertTargetSig = null;
            const currentLoc = this.getEffectiveLocaleKey();
            const liveCount = this.countNodes(this.items);
            this.localeSummaries.forEach((s) => {
                if (s.locale === currentLoc) {
                    s.savedItemCount = liveCount;
                    s.itemCount = liveCount;
                    s.hasDraft = false;
                }
            });
            if (Array.isArray(payload.availableMenus)) {
                this.availableMenus = payload.availableMenus;
            }
            this.syncCurrentMenuInCatalog();
            this.syncDomValuesSnapshot(this.items, {
                brokenIds: Array.from(this.brokenIds),
                staleLabels: this.staleLabels,
            });
            this.renderTree(false);
            this.refreshLoadedSources();
            this.syncHiddenInput(false);
            this.showToast(this.t('server_draft_discarded', 'Taslak iptal edildi, canlı menü yüklendi'));
        } catch (err) {
            if (
                err?.name !== 'AbortError'
                && this.element.isConnected
                && this.saveAbortController === ctrl
                && (this.menuContextEpoch || 0) === epochAtStart
                && this.codeValue === codeAtStart
                && this.localeValue === localeAtStart
            ) {
                this.showToast(err.message || this.t('save_error', 'Kaydetme hatası'));
            }
        } finally {
            this.releaseAbortController(ctrl);
            if (this.saveAbortController === ctrl) {
                this.saveAbortController = null;
                this.isSaving = false;
                if (this.hasSaveBtnTarget) {
                    this.saveBtnTarget.disabled = false;
                }
                if (this.hasSaveDraftBtnTarget) {
                    this.saveDraftBtnTarget.disabled = false;
                }
                if (this.hasServerDraftBannerTarget) {
                    this.serverDraftBannerTarget.querySelectorAll('button').forEach((b) => {
                        b.disabled = false;
                    });
                }
            }
        }
    }

    /* ---------------- Render Tree ---------------- */
    renderTree(emitChange = true) {
        clearTimeout(this.filterTimer);
        this.filterTimer = null;
        if (!this.hasTreeRootTarget) {
            return;
        }
        if (this.dragState) {
            this.cancelDrag();
        }

        this.editorFieldHistoryKey = null;
        this.treeIndex = this.buildTreeIndex(this.items);
        if (this.openEditorId && !this.treeIndex.byId.has(this.openEditorId)) {
            this.openEditorId = null;
            this.customRolesModeForId = null;
            this.closeIconPickerState();
        }

        // Preserve open <details> disclosure panels for the active inline editor across full tree re-renders.
        const openSections = new Set();
        const prevEditor = this.openEditorId
            ? this.treeRootTarget.querySelector(`.lmb-node-editor[data-editor-for="${this.escapeSelector(this.openEditorId)}"]`)
            : null;
        if (prevEditor) {
            prevEditor.querySelectorAll('details[data-editor-section][open]').forEach((d) => {
                openSections.add(d.dataset.editorSection);
            });
        }
        this.preservedEditorSections = openSections;

        let movingInfo = null;
        if (this.movingNodeId) {
            const movingCtx = this.findNodeContext(this.movingNodeId);
            if (movingCtx) {
                movingInfo = {
                    id: movingCtx.node.id,
                    node: movingCtx.node,
                    subtreeDepth: this.treeIndex.subtreeDepthById.get(movingCtx.node.id) || 1,
                };
            } else {
                this.movingNodeId = null;
            }
        }
        this.renderMoveBanner(movingInfo);
        this.renderMenuBar();
        this.renderLocaleBar();
        this.renderLocaleCopyBanner();
        this.renderServerDraftBanner();
        this.renderBrokenBanner();
        this.renderStaleBanner();
        this.renderDraftBanner();
        this.renderInsertTargetOptions();

        if (!this.items.length) {
            this.activeFilter = 'all';
            this.lastFilterState = null;
            this.duplicateKeys = new Map();
            this.renderFilterPills();
            this.renderBulkBar();
            this.treeRootTarget.innerHTML = `<li class="lmb-empty"><strong>${this.escapeHtml(this.t('empty_title', 'Menü boş'))}</strong><br/><span style="font-size:12.5px;">${this.escapeHtml(this.t('empty_hint', 'Sol panelden bağlantı veya içerik ekleyin.'))}</span></li>`;
            this.updateMetaUI();
            if (emitChange) {
                this.syncHiddenInput(true);
                this.refreshLoadedSources();
            }
            return;
        }

        const diag = this.computeTreeDiagnostics(this.items);
        this.duplicateKeys = diag.duplicateKeys;
        this.renderFilterPills(diag.statusCounts);

        const trimmedQuery = this.searchQuery.trim();
        this.lastFilterState = (trimmedQuery !== '' || this.activeFilter !== 'all')
            ? this.computeCombinedFilter(this.items, trimmedQuery, this.activeFilter)
            : null;
        if (this.openEditorId && this.lastFilterState && !this.lastFilterState.visibleIds.has(this.openEditorId)) {
            this.openEditorId = null;
            this.customRolesModeForId = null;
            this.closeIconPickerState();
        }
        this.renderBulkBar();

        if (this.lastFilterState && this.lastFilterState.matchIds.size === 0) {
            this.treeRootTarget.innerHTML = `<li class="lmb-empty"><strong>${this.escapeHtml(this.t('no_results', 'Sonuç bulunamadı'))}</strong></li>`;
            this.updateMetaUI();
            if (emitChange) {
                this.syncHiddenInput(true);
                this.refreshLoadedSources();
            }
            return;
        }

        this.treeRootTarget.innerHTML = this.items
            .map((item, idx) => this.renderNodeHTML(
                item,
                1,
                idx,
                this.items.length,
                this.lastFilterState,
                movingInfo,
                false,
                idx > 0 && this.items[idx - 1].type === 'divider',
            ))
            .join('');
        this.bindTreeEvents();
        this.updateMetaUI();
        if (emitChange) {
            this.syncHiddenInput(true);
            this.refreshLoadedSources();
        }
    }

    renderNodeHTML(item, depth, index = 0, siblingCount = 1, filterState = null, movingInfo = null, insideMovingSubtree = false, prevIsDivider = false) {
        if (filterState && !filterState.visibleIds.has(item.id)) {
            return '';
        }

        const hasChildren = Array.isArray(item.children) && item.children.length > 0;
        const isCollapsed = !filterState && this.collapsedIds.has(item.id);
        const isEditing = this.openEditorId === item.id;
        const isMatch = filterState ? filterState.matchIds.has(item.id) : false;
        const isDivider = item.type === 'divider';
        const isHeading = item.type === 'heading';
        const sourceMeta = this.sourceMap?.get(item.type);
        const typeLabel = isDivider
            ? this.t('type_divider', 'Ayırıcı')
            : (isHeading ? this.t('type_heading', 'Başlık') : (sourceMeta ? sourceMeta.label : this.t('type_custom', 'Özel Link')));

        const subtreeDepth = this.treeIndex?.subtreeDepthById.get(item.id) ?? this.getSubtreeDepth(item);
        const descCount = this.treeIndex ? ((this.treeIndex.countById.get(item.id) || 1) - 1) : this.countNodes(item.children || []);
        const isFirst = filterState !== null || index === 0;
        const isLast = filterState !== null || index >= siblingCount - 1;
        const canOutdent = depth > 1;
        const canIndent = filterState === null && index > 0 && !prevIsDivider && (depth + subtreeDepth <= this.maxDepthValue);
        const navState = { isFirst, isLast, canOutdent, canIndent };

        const isMovingSource = movingInfo !== null && item.id === movingInfo.id;
        const isMovingDescendant = movingInfo !== null && !isMovingSource && insideMovingSubtree;

        let rightActionsHtml = '';
        if (movingInfo !== null) {
            if (isMovingSource) {
                rightActionsHtml = `
                    <div class="lmb-node-actions">
                        <button class="lmb-btn lmb-btn-sm lmb-btn-ghost" data-node-action="cancel-move" type="button">${this.svgIcon('x', 13)} ${this.escapeHtml(this.t('cancel', 'İptal'))}</button>
                    </div>
                `;
            } else if (!isMovingDescendant) {
                const canSibling = (depth - 1 + movingInfo.subtreeDepth) <= this.maxDepthValue;
                const canInside = !isDivider && (depth + movingInfo.subtreeDepth) <= this.maxDepthValue;
                rightActionsHtml = `
                    <div class="lmb-place-actions">
                        ${canSibling ? `<button class="lmb-btn lmb-btn-sm lmb-place-btn" data-place-target="${this.escapeAttr(item.id)}" data-place-pos="before" type="button" title="${this.escapeAttr(this.t('place_before', 'Üstüne'))}">${this.svgIcon('arrow-up', 12)} ${this.escapeHtml(this.t('place_before', 'Üstüne'))}</button>` : ''}
                        ${canSibling ? `<button class="lmb-btn lmb-btn-sm lmb-place-btn" data-place-target="${this.escapeAttr(item.id)}" data-place-pos="after" type="button" title="${this.escapeAttr(this.t('place_after', 'Altına'))}">${this.svgIcon('arrow-down', 12)} ${this.escapeHtml(this.t('place_after', 'Altına'))}</button>` : ''}
                        ${canInside ? `<button class="lmb-btn lmb-btn-sm lmb-place-btn lmb-place-btn-inside" data-place-target="${this.escapeAttr(item.id)}" data-place-pos="inside" type="button" title="${this.escapeAttr(this.t('place_inside', 'İçine'))}">${this.svgIcon('corner-down-right', 12)} ${this.escapeHtml(this.t('place_inside', 'İçine'))}</button>` : ''}
                    </div>
                `;
            }
        } else {
            rightActionsHtml = `
                <span class="lmb-badge lmb-badge-type ${isHeading ? 'lmb-badge-heading' : ''} ${isDivider ? 'lmb-badge-divider' : ''}">${this.escapeHtml(typeLabel)}</span>
                <div class="lmb-node-actions">
                    <div class="lmb-action-group">
                        <button class="lmb-btn lmb-btn-icon lmb-btn-ghost" data-node-action="move-up" data-id="${this.escapeAttr(item.id)}" type="button" title="${this.escapeAttr(this.t('move_up', 'Yukarı'))}" aria-label="${this.escapeAttr(this.t('move_up', 'Yukarı'))}" ${isFirst ? 'disabled' : ''}>${this.svgIcon('arrow-up', 14)}</button>
                        <button class="lmb-btn lmb-btn-icon lmb-btn-ghost" data-node-action="move-down" data-id="${this.escapeAttr(item.id)}" type="button" title="${this.escapeAttr(this.t('move_down', 'Aşağı'))}" aria-label="${this.escapeAttr(this.t('move_down', 'Aşağı'))}" ${isLast ? 'disabled' : ''}>${this.svgIcon('arrow-down', 14)}</button>
                        <button class="lmb-btn lmb-btn-icon lmb-btn-ghost lmb-quick-indent" data-node-action="outdent" data-id="${this.escapeAttr(item.id)}" type="button" title="${this.escapeAttr(this.t('outdent', 'Üst seviyeye çıkar'))}" aria-label="${this.escapeAttr(this.t('outdent', 'Üst seviyeye çıkar'))}" ${!canOutdent ? 'disabled' : ''}>${this.svgIcon('outdent', 14)}</button>
                        <button class="lmb-btn lmb-btn-icon lmb-btn-ghost lmb-quick-indent" data-node-action="indent" data-id="${this.escapeAttr(item.id)}" type="button" title="${this.escapeAttr(this.t('indent', 'Alt öğe yap'))}" aria-label="${this.escapeAttr(this.t('indent', 'Alt öğe yap'))}" ${!canIndent ? 'disabled' : ''}>${this.svgIcon('indent', 14)}</button>
                    </div>
                    <span class="lmb-action-sep" aria-hidden="true"></span>
                    <button class="lmb-btn lmb-btn-icon lmb-btn-ghost" data-node-action="open-move-modal" data-id="${this.escapeAttr(item.id)}" type="button" title="${this.escapeAttr(this.t('move_to', 'Konuma taşı...'))}" aria-label="${this.escapeAttr(this.t('move_to', 'Konuma taşı...'))}">${this.svgIcon('move', 14)}</button>
                    <button class="lmb-btn lmb-btn-icon lmb-btn-ghost" data-node-action="start-move" data-id="${this.escapeAttr(item.id)}" type="button" title="${this.escapeAttr(this.t('move_cut', 'Kes ve taşı'))}" aria-label="${this.escapeAttr(this.t('move_cut', 'Kes ve taşı'))}">${this.svgIcon('scissors', 14)}</button>
                    <button class="lmb-btn lmb-btn-icon lmb-btn-ghost" data-node-action="toggle-edit" data-id="${this.escapeAttr(item.id)}" type="button" title="${this.escapeAttr(this.t('edit_item', 'Düzenle'))}" aria-label="${this.escapeAttr(this.t('edit_item', 'Düzenle'))}" aria-expanded="${isEditing ? 'true' : 'false'}">${this.svgIcon('pencil', 14)}</button>
                    <button class="lmb-btn lmb-btn-icon lmb-btn-danger-ghost" data-node-action="delete" data-id="${this.escapeAttr(item.id)}" type="button" title="${this.escapeAttr(this.t('delete_items', 'Sil'))}" aria-label="${this.escapeAttr(this.t('delete_items', 'Sil'))}">${this.svgIcon('trash', 14)}</button>
                </div>
            `;
        }

        const isBroken = this.brokenIds.has(item.id);
        const isScheduled = Boolean(item.visibleFrom || item.visibleUntil);
        const hasRoles = Array.isArray(item.roles) && item.roles.length > 0;
        const isChecked = this.selectedIds.has(item.id);
        const dupKey = this.getDuplicateKey(item);
        const dupCount = dupKey ? (this.duplicateKeys.get(dupKey) || 0) : 0;
        const iconPreviewHtml = item.icon ? this.renderIconPreview(item.icon, 13) : '';

        const cardClasses = [
            'lmb-node-card',
            isDivider ? 'is-divider' : '',
            isHeading ? 'is-heading' : '',
            !item.visible ? 'is-hidden-item' : '',
            isMatch ? 'is-match-highlight' : '',
            isBroken ? 'is-broken-item' : '',
            isChecked ? 'is-bulk-selected' : '',
            isMovingSource ? 'is-moving-source' : '',
            isMovingDescendant ? 'is-moving-descendant' : '',
        ].filter(Boolean).join(' ');

        const childInsideMoving = insideMovingSubtree || isMovingSource;
        const childrenHtml = hasChildren && !isCollapsed
            ? item.children.map((c, idx) => this.renderNodeHTML(
                c,
                depth + 1,
                idx,
                item.children.length,
                filterState,
                movingInfo,
                childInsideMoving,
                idx > 0 && item.children[idx - 1].type === 'divider',
            )).join('')
            : '';

        const editToggleAttrs = movingInfo === null
            ? ` data-node-action="toggle-edit" data-id="${this.escapeAttr(item.id)}"`
            : '';
        const mainBodyHtml = isDivider
            ? `<div class="lmb-node-main lmb-divider-main"${editToggleAttrs}>
                    <span class="lmb-divider-line"></span>
                    <span class="lmb-divider-tag">${this.escapeHtml(this.t('divider_label', 'Ayırıcı Çizgi'))}</span>
                    <span class="lmb-divider-line"></span>
                    ${!item.visible ? `<span class="lmb-badge-count">${this.escapeHtml(this.t('hidden', 'Gizli'))}</span>` : ''}
                    ${item.hideOnMobile ? `<span class="lmb-badge-count" title="${this.escapeAttr(this.t('field_hide_mobile', 'Mobilde gizle'))}">${this.svgIcon('smartphone', 11)}</span>` : ''}
                    ${item.hideOnDesktop ? `<span class="lmb-badge-count" title="${this.escapeAttr(this.t('field_hide_desktop', 'Masaüstünde gizle'))}">${this.svgIcon('monitor', 11)}</span>` : ''}
               </div>`
            : `<div class="lmb-node-main"${editToggleAttrs}>
                    <span class="lmb-node-icon-preview" data-card-icon-slot ${iconPreviewHtml ? '' : 'hidden'}>${iconPreviewHtml}</span>
                    <span class="lmb-node-title" title="${this.escapeAttr(item.label)}">${this.escapeHtml(item.label)}</span>
                    <span data-badge-slot>${this.renderBadgeHTML(item)}</span>
                    ${item.dynamic ? `<span class="lmb-badge lmb-badge-dynamic" title="${this.escapeAttr(this.t('field_dynamic', 'Alt öğeleri kaynaktan canlı doldur'))}">${this.svgIcon('zap', 10)} ${this.escapeHtml(this.t('dynamic_badge', 'Canlı'))}</span>` : ''}
                    ${dupCount > 1 ? `<span class="lmb-badge lmb-badge-dup" title="${this.escapeAttr(this.t('duplicate_hint', 'Bu bağlantı menüde birden fazla kez geçiyor'))}">${dupCount}×</span>` : ''}
                    ${isBroken ? `<span class="lmb-badge lmb-badge-broken" title="${this.escapeAttr(this.t('broken_link', 'Kaynak Silinmiş'))}">${this.svgIcon('alert-triangle', 11)} ${this.escapeHtml(this.t('broken_link', 'Kaynak Silinmiş'))}</span>` : ''}
                    ${item.syncLabel ? `<span class="lmb-badge-count" title="${this.escapeAttr(this.t('field_sync_label', 'Başlığı kaynaktan otomatik eşitle'))}">${this.svgIcon('refresh-cw', 11)}</span>` : ''}
                    ${item.syncBadge ? `<span class="lmb-badge-count" title="${this.escapeAttr(this.t('sync_badge_hint', 'Rozet kaynaktan otomatik eşitlenir'))}">${this.svgIcon('tag', 11)}</span>` : ''}
                    <span data-schedule-slot>${isScheduled ? `<span class="lmb-badge-count" title="${this.escapeAttr(this.t('scheduled_badge', 'Zamanlı'))}">${this.svgIcon('clock', 11)}</span>` : ''}</span>
                    <span data-roles-slot>${hasRoles ? `<span class="lmb-badge-count" title="${this.escapeAttr(item.roles.join(', '))}">${this.svgIcon('lock', 11)}</span>` : ''}</span>
                    ${item.hideOnMobile ? `<span class="lmb-badge-count" title="${this.escapeAttr(this.t('field_hide_mobile', 'Mobilde gizle'))}">${this.svgIcon('smartphone', 11)}</span>` : ''}
                    ${item.hideOnDesktop ? `<span class="lmb-badge-count" title="${this.escapeAttr(this.t('field_hide_desktop', 'Masaüstünde gizle'))}">${this.svgIcon('monitor', 11)}</span>` : ''}
                    ${!item.visible ? `<span class="lmb-badge-count">${this.escapeHtml(this.t('hidden', 'Gizli'))}</span>` : ''}
                    ${hasChildren && isCollapsed ? `<span class="lmb-badge-count">+${descCount}</span>` : ''}
                    ${!isHeading ? `<span class="lmb-node-url">${this.escapeHtml(item.url ?? '')}</span>` : ''}
               </div>`;

        return `
            <li class="lmb-tree-node" data-id="${this.escapeAttr(item.id)}" data-depth="${depth}">
                <div class="${cardClasses}" data-card-id="${this.escapeAttr(item.id)}" tabindex="0">
                    <div class="lmb-node-row">
                        ${this.selectMode ? `<input class="lmb-bulk-checkbox" type="checkbox" data-bulk-check="${this.escapeAttr(item.id)}" aria-label="${this.escapeAttr(this.displayLabel(item))}" ${isChecked ? 'checked' : ''} />` : ''}
                        <div class="lmb-drag-handle" data-drag-handle="${this.escapeAttr(item.id)}" title="${this.escapeAttr(this.t('drag_hint', 'Sürükle'))}">
                            ${this.svgIcon('grip', 14)}
                        </div>

                        ${hasChildren && (filterState === null || childrenHtml !== '')
                            ? `<button class="lmb-collapse-btn ${isCollapsed ? 'is-collapsed' : ''}" data-node-action="collapse" data-id="${this.escapeAttr(item.id)}" type="button" aria-expanded="${!isCollapsed}" aria-label="${this.escapeAttr(this.displayLabel(item))}"${filterState !== null ? ' disabled' : ''}>
                                   ${this.svgIcon('chevron-down', 14)}
                               </button>`
                            : '<span class="lmb-collapse-placeholder"></span>'
                        }

                        ${mainBodyHtml}

                        ${rightActionsHtml}
                    </div>

                    ${isEditing ? this.renderInlineEditorHTML(item, navState, depth) : ''}
                </div>

                ${childrenHtml ? `<ul class="lmb-tree-children">${childrenHtml}</ul>` : ''}
            </li>
        `;
    }

    renderBadgeHTML(item) {
        const badgeText = String(item?.badge ?? '').trim();
        if (badgeText === '') {
            return '';
        }
        const variant = ALLOWED_BADGE_VARIANTS.has(item.badgeVariant) ? item.badgeVariant : 'new';
        let customStyle = '';
        if (variant === 'custom' && item.badgeColor) {
            const safeBg = this.sanitizeColor(item.badgeColor);
            const textColor = this.getContrastTextColor(safeBg);
            customStyle = ` style="background:${safeBg};color:${textColor};"`;
        }
        return `<span class="lmb-badge lmb-badge-${variant}"${customStyle}>${this.escapeHtml(badgeText)}</span>`;
    }

    getContrastTextColor(hex) {
        const clean = String(hex || '').replace(/^#/, '');
        let r = 79;
        let g = 70;
        let b = 229;
        let a = 1;
        if (clean.length === 3 || clean.length === 4) {
            r = parseInt(clean[0] + clean[0], 16);
            g = parseInt(clean[1] + clean[1], 16);
            b = parseInt(clean[2] + clean[2], 16);
            if (clean.length === 4) {
                a = parseInt(clean[3] + clean[3], 16) / 255;
            }
        } else if (clean.length === 6 || clean.length === 8) {
            r = parseInt(clean.slice(0, 2), 16);
            g = parseInt(clean.slice(2, 4), 16);
            b = parseInt(clean.slice(4, 6), 16);
            if (clean.length === 8) {
                a = parseInt(clean.slice(6, 8), 16) / 255;
            }
        }
        if (a < 1) {
            r = Math.round((r * a) + (255 * (1 - a)));
            g = Math.round((g * a) + (255 * (1 - a)));
            b = Math.round((b * a) + (255 * (1 - a)));
        }
        const toLinear = (c) => {
            const s = c / 255;
            return s <= 0.03928 ? s / 12.92 : Math.pow((s + 0.055) / 1.055, 2.4);
        };
        const lum = (0.2126 * toLinear(r)) + (0.7152 * toLinear(g)) + (0.0722 * toLinear(b));
        return lum > 0.1791 ? '#000000' : '#ffffff';
    }

    editorFieldId(key) {
        const uid = this.instanceUid || 'ed';
        const cleanKey = String(key || 'field').replace(/[^a-zA-Z0-9_-]/g, '_');
        return `lmb-${uid}-${cleanKey}`;
    }

    renderMediaFieldHTML({ fieldName, label, value, placeholder, inputId = null }) {
        const displayValue = value === null || value === undefined || value === false ? '' : String(value);
        const rawValue = displayValue.trim();
        const safeThumb = rawValue !== '' && this.isSafeUrl(rawValue, {
            allowRelative: true,
            allowMailtoTel: false,
            allowFragmentOnly: false,
        }) ? rawValue : '';
        const fid = inputId || this.editorFieldId(`extra_${fieldName}`);

        return `
            <div>
                <label class="lmb-label" for="${this.escapeAttr(fid)}">${this.escapeHtml(label)}</label>
                <div class="lmb-media-field">
                    <span class="lmb-media-thumb" data-media-thumb="${this.escapeAttr(fieldName)}">${safeThumb ? `<img src="${this.escapeAttr(safeThumb)}" alt="" loading="lazy" />` : this.svgIcon('image', 15)}</span>
                    <input id="${this.escapeAttr(fid)}" class="lmb-input" type="text" inputmode="url" maxlength="2048" data-extra-field="${this.escapeAttr(fieldName)}" data-extra-type="image" placeholder="${this.escapeAttr(placeholder ?? '')}" value="${this.escapeAttr(displayValue)}" />
                    ${this.fileManagerEnabledValue ? `<button class="lmb-btn lmb-btn-sm lmb-media-pick-btn" type="button" data-pick-media="${this.escapeAttr(fieldName)}">${this.svgIcon('folder', 13)} <span>${this.escapeHtml(this.t('pick_image', 'Dosya Seç'))}</span></button>` : ''}
                    <button class="lmb-btn lmb-btn-icon lmb-btn-ghost" type="button" data-clear-media="${this.escapeAttr(fieldName)}" title="${this.escapeAttr(this.t('clear_image', 'Görseli Kaldır'))}" aria-label="${this.escapeAttr(this.t('clear_image', 'Görseli Kaldır'))}" ${safeThumb ? '' : 'hidden'}>${this.svgIcon('x', 13)}</button>
                </div>
            </div>
        `;
    }

    bindMediaThumbErrorFallback(thumbEl) {
        if (!thumbEl) {
            return;
        }
        const img = thumbEl.querySelector('img');
        if (!img) {
            return;
        }
        img.addEventListener('error', () => {
            if (thumbEl.isConnected) {
                thumbEl.innerHTML = this.svgIcon('image', 15);
            }
        }, { once: true });
    }

    refreshMediaFieldPreview(editor, fieldKey, value) {
        if (!editor) {
            return;
        }
        const safeKey = this.escapeSelector(fieldKey);
        const raw = (value === null || value === undefined || value === false ? '' : String(value)).trim();
        const safeThumb = raw !== '' && this.isSafeUrl(raw, {
            allowRelative: true,
            allowMailtoTel: false,
            allowFragmentOnly: false,
        }) ? raw : '';

        const thumbEl = editor.querySelector(`[data-media-thumb="${safeKey}"]`);
        if (thumbEl) {
            thumbEl.innerHTML = safeThumb ? `<img src="${this.escapeAttr(safeThumb)}" alt="" loading="lazy" />` : this.svgIcon('image', 15);
            this.bindMediaThumbErrorFallback(thumbEl);
        }
        const clearBtn = editor.querySelector(`[data-clear-media="${safeKey}"]`);
        if (clearBtn) {
            clearBtn.hidden = safeThumb === '';
        }
    }

    async openFileManagerPicker(fieldKey, editor, ctx, triggerBtn = null) {
        if (this.isPickingMedia || !fieldKey || FORBIDDEN_MAP_KEYS.has(String(fieldKey).toLowerCase()) || !ctx) {
            return;
        }
        this.isPickingMedia = true;
        if (triggerBtn) {
            triggerBtn.disabled = true;
        }
        const startCode = this.codeValue;
        const startLocale = this.localeValue;
        const epochAtStart = this.menuContextEpoch || 0;

        try {
            const files = await this.invokeLiveUXFileManager({
                profile: this.fileManagerProfileValue || 'default',
                locale: this.localeValue || '',
                mode: 'modal',
                multiple: false,
                type: 'image',
            });
            if (!this.element.isConnected || this.codeValue !== startCode || this.localeValue !== startLocale || (this.menuContextEpoch || 0) !== epochAtStart) {
                return;
            }
            const freshCtx = this.findNodeContext(ctx.node.id);
            if (!freshCtx) {
                return;
            }
            const list = Array.isArray(files) ? files : (files ? [files] : []);
            const picked = list[0];
            if (!picked) {
                return;
            }
            const rawUrl = typeof picked === 'string'
                ? picked
                : (picked.url || picked.downloadUrl || (picked.path ? `/${String(picked.path).replace(/^\/+/, '')}` : ''));
            const candidate = String(rawUrl || '').trim();
            if (!candidate || candidate.length > 2048 || !this.isSafeUrl(candidate, { allowRelative: true, allowMailtoTel: false, allowFragmentOnly: false })) {
                this.showToast(this.t('unsafe_url', 'Geçersiz URL protokolü'));
                return;
            }

            this.pushHistory();
            this.editorFieldHistoryKey = null;
            freshCtx.node.extra = freshCtx.node.extra && typeof freshCtx.node.extra === 'object' && !Array.isArray(freshCtx.node.extra)
                ? freshCtx.node.extra
                : {};
            freshCtx.node.extra[fieldKey] = candidate;

            const activeEditor = editor?.isConnected
                ? editor
                : (this.hasTreeRootTarget ? this.treeRootTarget.querySelector(`.lmb-node-editor[data-editor-for="${this.escapeSelector(freshCtx.node.id)}"]`) : null);
            const input = activeEditor?.querySelector(`[data-extra-field="${this.escapeSelector(fieldKey)}"]`);
            if (input) {
                input.value = candidate;
                input.classList.remove('is-invalid');
                input.removeAttribute('aria-invalid');
            }
            this.refreshMediaFieldPreview(activeEditor, fieldKey, candidate);
            this.updateMetaUI();
            this.syncHiddenInput();
        } catch {
            // Cancelled by user.
        } finally {
            this.isPickingMedia = false;
            if (triggerBtn && triggerBtn.isConnected) {
                triggerBtn.disabled = false;
            }
        }
    }

    invokeLiveUXFileManager(options = {}) {
        if (typeof window !== 'undefined' && typeof window.LiveUXFileManager?.open === 'function') {
            return window.LiveUXFileManager.open(options);
        }

        if (typeof window === 'undefined' || typeof document === 'undefined' || typeof CustomEvent !== 'function') {
            return Promise.resolve([]);
        }

        return new Promise((resolve, reject) => {
            const buildEvent = () => new CustomEvent('liveux:file-manager:open', {
                cancelable: true,
                detail: {
                    profile: options.profile || 'default',
                    locale: options.locale || '',
                    mode: options.mode || 'modal',
                    multiple: Boolean(options.multiple),
                    type: options.type || 'image',
                    resolve,
                    reject,
                },
            });

            if (!window.dispatchEvent(buildEvent())) {
                return;
            }

            let host = document.querySelector('[data-controller~="liveux--file-manager-bundle--dialog"]')
                || document.querySelector('[data-liveux-fm-dialog-host]');
            const safeDialogUrl = String(this.fileManagerDialogUrlValue || '').trim();
            if (!host && safeDialogUrl && this.isSafeUrl(safeDialogUrl, { allowRelative: true, allowMailtoTel: false, allowFragmentOnly: false }) && document.body) {
                host = document.createElement('div');
                host.id = 'liveux-fm-dialog-host';
                host.setAttribute('data-liveux-fm-dialog-host', '1');
                host.setAttribute('data-liveux--file-manager-bundle--dialog-frame-url-value', safeDialogUrl);
                host.setAttribute('data-liveux--file-manager-bundle--dialog-profile-value', options.profile || 'default');
                const dlg = document.createElement('dialog');
                dlg.className = 'liveux-fm-dialog';
                dlg.setAttribute('data-liveux--file-manager-bundle--dialog-target', 'dialog');
                dlg.setAttribute('data-action', 'mousedown->liveux--file-manager-bundle--dialog#onBackdropMouseDown click->liveux--file-manager-bundle--dialog#backdropClick cancel->liveux--file-manager-bundle--dialog#onDialogCancel close->liveux--file-manager-bundle--dialog#onDialogClose focusin->liveux--file-manager-bundle--dialog#onDialogFocusIn keydown->liveux--file-manager-bundle--dialog#onDialogKeydown');
                const body = document.createElement('div');
                body.className = 'liveux-fm-dialog-body';
                body.setAttribute('data-liveux--file-manager-bundle--dialog-target', 'body');
                dlg.appendChild(body);
                host.appendChild(dlg);
                document.body.appendChild(host);
            }

            if (!host) {
                resolve([]);
                return;
            }
            const desiredProfile = options.profile || 'default';
            if (host.getAttribute('data-liveux--file-manager-bundle--dialog-profile-value') !== desiredProfile) {
                host.setAttribute('data-liveux--file-manager-bundle--dialog-profile-value', desiredProfile);
            }
            if (safeDialogUrl && this.isSafeUrl(safeDialogUrl, { allowRelative: true, allowMailtoTel: false, allowFragmentOnly: false })
                && host.getAttribute('data-liveux--file-manager-bundle--dialog-frame-url-value') !== safeDialogUrl) {
                host.setAttribute('data-liveux--file-manager-bundle--dialog-frame-url-value', safeDialogUrl);
            }

            const existingCtrl = (host.getAttribute('data-controller') || '').trim();
            const hasDialogController = existingCtrl.split(/\s+/).includes('liveux--file-manager-bundle--dialog');
            if (hasDialogController && host.dataset.lmbFmReadyFailed === '1') {
                resolve([]);
                return;
            }

            let settled = false;
            if (!this.pendingFmCleanups) {
                this.pendingFmCleanups = new Set();
            }
            const cleanup = () => {
                window.removeEventListener('liveux:file-manager:dialog-ready', onReady);
                clearTimeout(timer);
                this.pendingFmCleanups?.delete(abortPending);
            };
            const abortPending = () => {
                if (settled) {
                    return;
                }
                settled = true;
                cleanup();
                resolve([]);
            };
            const finish = (timedOut = false) => {
                if (settled) {
                    return;
                }
                settled = true;
                cleanup();
                if (!this.element?.isConnected) {
                    resolve([]);
                    return;
                }
                if (window.dispatchEvent(buildEvent())) {
                    if (timedOut) {
                        host.dataset.lmbFmReadyFailed = '1';
                    }
                    resolve([]);
                } else {
                    delete host.dataset.lmbFmReadyFailed;
                }
            };
            const onReady = () => {
                delete host.dataset.lmbFmReadyFailed;
                finish(false);
            };
            const timer = setTimeout(() => finish(true), 4000);
            this.pendingFmCleanups.add(abortPending);
            window.addEventListener('liveux:file-manager:dialog-ready', onReady);

            if (!hasDialogController) {
                delete host.dataset.lmbFmReadyFailed;
                host.setAttribute('data-controller', existingCtrl ? `${existingCtrl} liveux--file-manager-bundle--dialog` : 'liveux--file-manager-bundle--dialog');
            }
        });
    }

    renderInlineEditorHTML(item, navState = { isFirst: false, isLast: false, canOutdent: true, canIndent: true }, depth = 1) {
        const isDivider = item.type === 'divider';
        const isHeading = item.type === 'heading';
        const sourceMeta = this.sourceMap?.get(item.type);
        const supportsDynamic = Boolean(sourceMeta?.dynamic);
        const roles = Array.isArray(item.roles) ? item.roles : [];
        let accessPreset = 'everyone';
        if (this.customRolesModeForId === item.id) {
            accessPreset = 'custom';
        } else if (roles.length === 1 && roles[0] === 'IS_AUTHENTICATED_FULLY') {
            accessPreset = 'auth';
        } else if (roles.length === 1 && roles[0] === 'IS_GUEST') {
            accessPreset = 'guest';
        } else if (roles.length === 1 && roles[0] === 'ROLE_ADMIN') {
            accessPreset = 'admin';
        } else if (roles.length > 0) {
            accessPreset = 'custom';
        }
        const attrs = item.attributes && typeof item.attributes === 'object' && !Array.isArray(item.attributes) ? item.attributes : {};
        const relTokens = String(attrs.rel || '').split(/\s+/).filter(Boolean).map((t) => t.toLowerCase());
        const extra = item.extra && typeof item.extra === 'object' && !Array.isArray(item.extra) ? item.extra : {};
        const configuredExtra = this.extraFieldsValue && typeof this.extraFieldsValue === 'object' && !Array.isArray(this.extraFieldsValue) ? this.extraFieldsValue : {};
        const hasCustomDescriptionConfig = Object.hasOwn(configuredExtra, 'description');
        const configuredExtraEntries = Object.entries(configuredExtra).filter(
            ([fieldName]) => !(depth === 1 && BUILTIN_MEGA_EXTRA_KEYS.has(fieldName)),
        );
        const extraText = (v) => (v === null || v === undefined || v === false ? '' : String(v));
        const hasNonEmptyExtra = (v) => extraText(v).trim() !== '';
        const hasConfiguredExtraValue = configuredExtraEntries.some(([k]) => Object.hasOwn(extra, k) && extra[k] !== undefined && extra[k] !== null && extra[k] !== '' && extra[k] !== false);
        const hasAdvanced = this.preservedEditorSections?.has('advanced') || this.customRolesModeForId === item.id || roles.length > 0 || Boolean(
            item.visibleFrom || item.visibleUntil || item.hideOnMobile || item.hideOnDesktop
            || item.syncLabel || item.syncBadge || item.dynamic || item.visibilityExpression
            || attrs.rel || attrs.title || extraText(extra.description) !== '' || hasConfiguredExtraValue
        );
        const hasMegaConfig = this.preservedEditorSections?.has('mega')
            || hasNonEmptyExtra(extra.megaColumns)
            || hasNonEmptyExtra(extra.bannerImage)
            || hasNonEmptyExtra(extra.bannerTitle)
            || hasNonEmptyExtra(extra.bannerText)
            || hasNonEmptyExtra(extra.bannerUrl)
            || hasNonEmptyExtra(extra.bannerCta);

        const extraFieldsHtml = configuredExtraEntries.map(([fieldName, cfg]) => {
            const label = cfg?.label || fieldName;
            const type = cfg?.type || 'text';
            const placeholder = cfg?.placeholder || '';
            const val = Object.hasOwn(extra, fieldName) ? extra[fieldName] : undefined;
            if (type === 'checkbox') {
                return `
                    <div style="display:flex;align-items:flex-end;padding-bottom:6px;">
                        <label class="lmb-toggle">
                            <input type="checkbox" data-extra-field="${this.escapeAttr(fieldName)}" data-extra-type="checkbox" ${val ? 'checked' : ''} />
                            ${this.escapeHtml(label)}
                        </label>
                    </div>
                `;
            }
            if (type === 'select' && cfg?.options && typeof cfg.options === 'object') {
                const opts = Object.entries(cfg.options).map(([optVal, optLabel]) => `
                    <option value="${this.escapeAttr(optVal)}" ${extraText(val) === String(optVal) ? 'selected' : ''}>${this.escapeHtml(optLabel)}</option>
                `).join('');
                const fid = this.editorFieldId(`extra_${fieldName}`);
                return `
                    <div>
                        <label class="lmb-label" for="${this.escapeAttr(fid)}">${this.escapeHtml(label)}</label>
                        <select id="${this.escapeAttr(fid)}" class="lmb-select" data-extra-field="${this.escapeAttr(fieldName)}" data-extra-type="select">
                            <option value="">—</option>
                            ${opts}
                        </select>
                    </div>
                `;
            }
            if (type === 'image') {
                return this.renderMediaFieldHTML({
                    fieldName,
                    label,
                    value: extraText(val),
                    placeholder: placeholder || this.t('placeholder_banner_image', 'https://... or /uploads/...'),
                });
            }
            const inputType = type === 'color' ? 'color' : 'text';
            const inputModeAttr = type === 'url' ? ' inputmode="url" maxlength="2048"' : (type === 'color' ? '' : ' maxlength="4096"');
            const inputValue = type === 'color' ? this.toHexColorInputValue(val || '#4f46e5') : extraText(val);
            const fid = this.editorFieldId(`extra_${fieldName}`);
            return `
                <div>
                    <label class="lmb-label" for="${this.escapeAttr(fid)}">${this.escapeHtml(label)}</label>
                    <input id="${this.escapeAttr(fid)}" class="lmb-input" type="${inputType}"${inputModeAttr} data-extra-field="${this.escapeAttr(fieldName)}" data-extra-type="${this.escapeAttr(type)}" placeholder="${this.escapeAttr(placeholder)}" value="${this.escapeAttr(inputValue)}" />
                </div>
            `;
        }).join('');

        const iconPickerPopoverHtml = this.iconPickerOpen ? this.renderIconPickerPopoverHTML(item.icon || '') : '';
        const fid = (k) => this.escapeAttr(this.editorFieldId(k));

        return `
            <div class="lmb-node-editor" data-editor-for="${this.escapeAttr(item.id)}">
                ${isDivider ? `
                    <div class="lmb-editor-grid">
                        <div>
                            <label class="lmb-label" for="${fid('divider_cssClass')}">${this.escapeHtml(this.t('field_css_class', 'CSS Sınıfı'))}</label>
                            <input id="${fid('divider_cssClass')}" class="lmb-input" maxlength="255" data-field="cssClass" value="${this.escapeAttr(item.cssClass || '')}" />
                        </div>
                        <div style="display:flex;align-items:flex-end;gap:14px;padding-bottom:6px;flex-wrap:wrap;">
                            <label class="lmb-toggle"><input type="checkbox" data-field="hideOnMobile" ${item.hideOnMobile ? 'checked' : ''} /> ${this.escapeHtml(this.t('field_hide_mobile', 'Mobilde gizle'))}</label>
                            <label class="lmb-toggle"><input type="checkbox" data-field="hideOnDesktop" ${item.hideOnDesktop ? 'checked' : ''} /> ${this.escapeHtml(this.t('field_hide_desktop', 'Masaüstünde gizle'))}</label>
                        </div>
                    </div>
                ` : `
                    <div class="lmb-editor-grid">
                        <div>
                            <label class="lmb-label" for="${fid('label')}">${this.escapeHtml(this.t('field_label', 'Başlık'))}</label>
                            <input id="${fid('label')}" class="lmb-input" maxlength="255" data-field="label" value="${this.escapeAttr(item.label)}" />
                        </div>
                        ${!isHeading ? `
                            <div>
                                <label class="lmb-label" for="${fid('url')}">${this.escapeHtml(this.t('field_url', 'URL'))}</label>
                                <input id="${fid('url')}" class="lmb-input" type="text" inputmode="url" maxlength="2048" data-field="url" value="${this.escapeAttr(item.url ?? '')}" />
                            </div>
                            <div>
                                <label class="lmb-label" for="${fid('target')}">${this.escapeHtml(this.t('field_target', 'Hedef'))}</label>
                                <select id="${fid('target')}" class="lmb-select" data-field="target">
                                    <option value="_self" ${item.target === '_self' ? 'selected' : ''}>_self</option>
                                    <option value="_blank" ${item.target === '_blank' ? 'selected' : ''}>_blank</option>
                                    <option value="_parent" ${item.target === '_parent' ? 'selected' : ''}>_parent</option>
                                    <option value="_top" ${item.target === '_top' ? 'selected' : ''}>_top</option>
                                </select>
                            </div>
                        ` : ''}
                        <div>
                            <label class="lmb-label" for="${fid('badge')}">${this.escapeHtml(this.t('field_badge', 'Rozet'))}</label>
                            <div style="display:flex;gap:6px;align-items:center;">
                                <input id="${fid('badge')}" class="lmb-input" maxlength="64" data-field="badge" value="${this.escapeAttr(item.badge ?? '')}" />
                                <select class="lmb-select" style="width:118px;" data-field="badgeVariant" aria-label="${this.escapeAttr(this.t('field_badge', 'Rozet'))}">
                                    <option value="new" ${item.badgeVariant === 'new' ? 'selected' : ''}>${this.escapeHtml(this.t('badge_new', 'Yeni'))}</option>
                                    <option value="promo" ${item.badgeVariant === 'promo' ? 'selected' : ''}>${this.escapeHtml(this.t('badge_promo', 'İndirim'))}</option>
                                    <option value="info" ${item.badgeVariant === 'info' ? 'selected' : ''}>${this.escapeHtml(this.t('badge_info', 'Bilgi'))}</option>
                                    <option value="warning" ${item.badgeVariant === 'warning' ? 'selected' : ''}>${this.escapeHtml(this.t('badge_warning', 'Uyarı'))}</option>
                                    <option value="neutral" ${item.badgeVariant === 'neutral' ? 'selected' : ''}>${this.escapeHtml(this.t('badge_neutral', 'Nötr'))}</option>
                                    <option value="dark" ${item.badgeVariant === 'dark' ? 'selected' : ''}>${this.escapeHtml(this.t('badge_dark', 'Koyu'))}</option>
                                    <option value="custom" ${item.badgeVariant === 'custom' ? 'selected' : ''}>${this.escapeHtml(this.t('badge_custom', 'Özel Renk'))}</option>
                                </select>
                                <input class="lmb-input" type="color" style="width:38px;padding:2px;flex-shrink:0;" data-field="badgeColor" data-badge-color-input title="${this.escapeAttr(this.t('field_badge_color', 'Özel Rozet Rengi'))}" aria-label="${this.escapeAttr(this.t('field_badge_color', 'Özel Rozet Rengi'))}" value="${this.escapeAttr(this.toHexColorInputValue(item.badgeColor || '#4f46e5'))}" ${item.badgeVariant === 'custom' ? '' : 'hidden'} />
                            </div>
                        </div>
                        <div class="lmb-icon-field-wrap">
                            <label class="lmb-label" for="${fid('icon')}">${this.escapeHtml(this.t('field_icon', 'İkon (UX Icon / CSS)'))}</label>
                            <div class="lmb-icon-input-row">
                                <span class="lmb-icon-input-preview" data-icon-live-preview>${this.renderIconPreview(item.icon || '', 15) || this.svgIcon('sparkles', 14)}</span>
                                <input id="${fid('icon')}" class="lmb-input" maxlength="100" data-field="icon" placeholder="lucide:home" value="${this.escapeAttr(item.icon || '')}" />
                                <button class="lmb-btn lmb-btn-sm" type="button" data-toggle-icon-picker aria-expanded="${this.iconPickerOpen ? 'true' : 'false'}">${this.escapeHtml(this.t('pick_icon', 'İkon Seç'))}</button>
                                <span data-icon-lock-slot>${this.renderIconLockStatusHTML(item.icon || '')}</span>
                            </div>
                            ${iconPickerPopoverHtml}
                        </div>
                        <div>
                            <label class="lmb-label" for="${fid('cssClass')}">${this.escapeHtml(this.t('field_css_class', 'CSS Sınıfı'))}</label>
                            <input id="${fid('cssClass')}" class="lmb-input" maxlength="255" data-field="cssClass" value="${this.escapeAttr(item.cssClass || '')}" />
                        </div>
                    </div>
                    <details class="lmb-editor-advanced" data-editor-section="advanced" ${hasAdvanced ? 'open' : ''}>
                        <summary>${this.escapeHtml(this.t('advanced_settings', 'Gelişmiş: Erişim, Zamanlama & SEO'))}</summary>
                        <div class="lmb-editor-grid" style="margin-top:10px;">
                            <div>
                                <label class="lmb-label" for="${fid('access')}">${this.escapeHtml(this.t('field_access', 'Erişim / Rol'))}</label>
                                <select id="${fid('access')}" class="lmb-select" data-access-preset>
                                    <option value="everyone" ${accessPreset === 'everyone' ? 'selected' : ''}>${this.escapeHtml(this.t('access_everyone', 'Herkes'))}</option>
                                    <option value="auth" ${accessPreset === 'auth' ? 'selected' : ''}>${this.escapeHtml(this.t('access_auth', 'Sadece Üyeler'))}</option>
                                    <option value="guest" ${accessPreset === 'guest' ? 'selected' : ''}>${this.escapeHtml(this.t('access_guest', 'Sadece Misafirler'))}</option>
                                    <option value="admin" ${accessPreset === 'admin' ? 'selected' : ''}>${this.escapeHtml(this.t('access_admin', 'Sadece Yöneticiler'))}</option>
                                    <option value="custom" ${accessPreset === 'custom' ? 'selected' : ''}>${this.escapeHtml(this.t('access_custom', 'Özel Roller'))}</option>
                                </select>
                            </div>
                            <div data-custom-roles-wrap ${accessPreset === 'custom' ? '' : 'hidden'}>
                                <label class="lmb-label" for="${fid('customRoles')}">${this.escapeHtml(this.t('field_roles_custom', 'Özel Roller (virgülle)'))}</label>
                                <input id="${fid('customRoles')}" class="lmb-input" data-custom-roles placeholder="${this.escapeAttr(this.t('placeholder_roles_custom', 'ROLE_EDITOR, ROLE_VIP'))}" value="${this.escapeAttr(roles.join(', '))}" />
                            </div>
                            <div>
                                <label class="lmb-label" for="${fid('visibleFrom')}">${this.escapeHtml(this.t('field_visible_from', 'Yayın Başlangıcı'))}</label>
                                <input id="${fid('visibleFrom')}" class="lmb-input" type="datetime-local" data-field="visibleFrom" value="${this.escapeAttr(this.toDateTimeLocalValue(item.visibleFrom))}" />
                            </div>
                            <div>
                                <label class="lmb-label" for="${fid('visibleUntil')}">${this.escapeHtml(this.t('field_visible_until', 'Yayın Bitişi'))}</label>
                                <input id="${fid('visibleUntil')}" class="lmb-input" type="datetime-local" data-field="visibleUntil" value="${this.escapeAttr(this.toDateTimeLocalValue(item.visibleUntil, true))}" />
                            </div>
                            ${!hasCustomDescriptionConfig ? `
                                <div>
                                    <label class="lmb-label" for="${fid('description')}">${this.escapeHtml(this.t('field_description', 'Alt Açıklama (Mega Menü)'))}</label>
                                    <input id="${fid('description')}" class="lmb-input" maxlength="4096" data-extra-field="description" value="${this.escapeAttr(extraText(extra.description))}" />
                                </div>
                            ` : ''}
                            ${!isHeading ? `
                                <div>
                                    <label class="lmb-label" for="${fid('titleAttr')}">${this.escapeHtml(this.t('field_title_attr', 'Link Title (Tooltip)'))}</label>
                                    <input id="${fid('titleAttr')}" class="lmb-input" maxlength="512" data-attr-field="title" value="${this.escapeAttr(attrs.title || '')}" />
                                </div>
                            ` : ''}
                            ${extraFieldsHtml}
                            ${this.expressionEnabledValue ? `
                                <div style="grid-column:1 / -1;">
                                    <label class="lmb-label" for="${fid('visibilityExpression')}">${this.escapeHtml(this.t('field_expression', 'Görünürlük İfadesi (Expression)'))}</label>
                                    <input id="${fid('visibilityExpression')}" class="lmb-input" maxlength="255" data-field="visibilityExpression" placeholder="is_granted('ROLE_VIP') and locale == 'tr'" value="${this.escapeAttr(item.visibilityExpression || '')}" />
                                </div>
                            ` : ''}
                            <div style="grid-column:1 / -1;">
                                <div class="lmb-rel-checks">
                                    <label class="lmb-toggle"><input type="checkbox" data-field="hideOnMobile" ${item.hideOnMobile ? 'checked' : ''} /> ${this.escapeHtml(this.t('field_hide_mobile', 'Mobilde gizle'))}</label>
                                    <label class="lmb-toggle"><input type="checkbox" data-field="hideOnDesktop" ${item.hideOnDesktop ? 'checked' : ''} /> ${this.escapeHtml(this.t('field_hide_desktop', 'Masaüstünde gizle'))}</label>
                                    ${item.entityId !== null && item.entityId !== undefined && item.entityId !== '' ? `<label class="lmb-toggle"><input type="checkbox" data-field="syncLabel" ${item.syncLabel ? 'checked' : ''} /> ${this.escapeHtml(this.t('field_sync_label', 'Başlığı kaynaktan otomatik eşitle'))}</label>` : ''}
                                    ${item.entityId !== null && item.entityId !== undefined && item.entityId !== '' ? `<label class="lmb-toggle"><input type="checkbox" data-field="syncBadge" ${item.syncBadge ? 'checked' : ''} /> ${this.escapeHtml(this.t('field_sync_badge', 'Rozeti kaynaktan otomatik eşitle'))}</label>` : ''}
                                    ${supportsDynamic ? `<label class="lmb-toggle"><input type="checkbox" data-field="dynamic" ${item.dynamic ? 'checked' : ''} /> ${this.escapeHtml(this.t('field_dynamic', 'Alt öğeleri kaynaktan canlı doldur'))}</label>` : ''}
                                    ${supportsDynamic && item.dynamic && this.dynamicUrlTemplateValue ? `<button class="lmb-btn lmb-btn-sm" type="button" data-node-action="detach-dynamic" data-id="${this.escapeAttr(item.id)}">${this.svgIcon('git-branch', 12)} ${this.escapeHtml(this.t('detach_dynamic', 'Statik Öğelere Dönüştür'))}</button>` : ''}
                                </div>
                            </div>
                            ${!isHeading ? `
                                <div style="grid-column:1 / -1;">
                                    <label class="lmb-label">${this.escapeHtml(this.t('field_rel_seo', 'SEO Nitelikleri (rel)'))}</label>
                                    <div class="lmb-rel-checks">
                                        <label class="lmb-toggle"><input type="checkbox" data-rel-token="nofollow" ${relTokens.includes('nofollow') ? 'checked' : ''} /> nofollow</label>
                                        <label class="lmb-toggle"><input type="checkbox" data-rel-token="sponsored" ${relTokens.includes('sponsored') ? 'checked' : ''} /> sponsored</label>
                                        <label class="lmb-toggle"><input type="checkbox" data-rel-token="ugc" ${relTokens.includes('ugc') ? 'checked' : ''} /> ugc</label>
                                    </div>
                                </div>
                            ` : ''}
                        </div>
                    </details>
                    ${depth === 1 ? `
                        <details class="lmb-editor-advanced" data-editor-section="mega" ${hasMegaConfig ? 'open' : ''}>
                            <summary>${this.escapeHtml(this.t('mega_settings', 'Mega Menü: Sütun & Promosyon Banner'))}</summary>
                            <div class="lmb-editor-grid" style="margin-top:10px;">
                                <div>
                                    <label class="lmb-label" for="${fid('megaColumns')}">${this.escapeHtml(this.t('field_mega_columns', 'Sütun Sayısı'))}</label>
                                    <select id="${fid('megaColumns')}" class="lmb-select" data-extra-field="megaColumns" data-extra-type="select">
                                        <option value="" ${!extra.megaColumns ? 'selected' : ''}>${this.escapeHtml(this.t('mega_cols_auto', 'Otomatik'))}</option>
                                        <option value="2" ${String(extra.megaColumns || '') === '2' ? 'selected' : ''}>2</option>
                                        <option value="3" ${String(extra.megaColumns || '') === '3' ? 'selected' : ''}>3</option>
                                        <option value="4" ${String(extra.megaColumns || '') === '4' ? 'selected' : ''}>4</option>
                                    </select>
                                </div>
                                ${this.renderMediaFieldHTML({
                                    fieldName: 'bannerImage',
                                    label: this.t('field_banner_image', 'Banner Görsel URL'),
                                    value: extraText(extra.bannerImage),
                                    placeholder: this.t('placeholder_banner_image', 'https://... or /uploads/...'),
                                    inputId: this.editorFieldId('bannerImage'),
                                })}
                                <div>
                                    <label class="lmb-label" for="${fid('bannerTitle')}">${this.escapeHtml(this.t('field_banner_title', 'Banner Başlığı'))}</label>
                                    <input id="${fid('bannerTitle')}" class="lmb-input" maxlength="4096" data-extra-field="bannerTitle" value="${this.escapeAttr(extraText(extra.bannerTitle))}" />
                                </div>
                                <div>
                                    <label class="lmb-label" for="${fid('bannerText')}">${this.escapeHtml(this.t('field_banner_text', 'Banner Kısa Metin'))}</label>
                                    <input id="${fid('bannerText')}" class="lmb-input" maxlength="4096" data-extra-field="bannerText" value="${this.escapeAttr(extraText(extra.bannerText))}" />
                                </div>
                                <div>
                                    <label class="lmb-label" for="${fid('bannerUrl')}">${this.escapeHtml(this.t('field_banner_url', 'Banner Link URL'))}</label>
                                    <input id="${fid('bannerUrl')}" class="lmb-input" type="text" inputmode="url" maxlength="2048" data-extra-field="bannerUrl" placeholder="${this.escapeAttr(this.t('placeholder_banner_url', '/campaigns'))}" value="${this.escapeAttr(extraText(extra.bannerUrl))}" />
                                </div>
                                <div>
                                    <label class="lmb-label" for="${fid('bannerCta')}">${this.escapeHtml(this.t('field_banner_cta', 'Banner Buton Metni'))}</label>
                                    <input id="${fid('bannerCta')}" class="lmb-input" maxlength="4096" data-extra-field="bannerCta" placeholder="${this.escapeAttr(this.t('placeholder_banner_cta', 'Explore'))}" value="${this.escapeAttr(extraText(extra.bannerCta))}" />
                                </div>
                            </div>
                        </details>
                    ` : ''}
                `}
                <div class="lmb-editor-move-bar">
                    <button class="lmb-btn lmb-btn-sm" data-node-action="move-root-top" data-id="${this.escapeAttr(item.id)}" type="button">${this.svgIcon('arrow-up-to-line', 13)} ${this.escapeHtml(this.t('move_root_top', 'En Üste'))}</button>
                    <button class="lmb-btn lmb-btn-sm" data-node-action="move-root-bottom" data-id="${this.escapeAttr(item.id)}" type="button">${this.svgIcon('arrow-down-to-line', 13)} ${this.escapeHtml(this.t('move_root_bottom', 'En Alta'))}</button>
                    <button class="lmb-btn lmb-btn-sm" data-node-action="move-up" data-id="${this.escapeAttr(item.id)}" type="button" ${navState.isFirst ? 'disabled' : ''}>${this.svgIcon('arrow-up', 13)} ${this.escapeHtml(this.t('move_up', 'Yukarı'))}</button>
                    <button class="lmb-btn lmb-btn-sm" data-node-action="move-down" data-id="${this.escapeAttr(item.id)}" type="button" ${navState.isLast ? 'disabled' : ''}>${this.svgIcon('arrow-down', 13)} ${this.escapeHtml(this.t('move_down', 'Aşağı'))}</button>
                    <button class="lmb-btn lmb-btn-sm" data-node-action="outdent" data-id="${this.escapeAttr(item.id)}" type="button" title="${this.escapeAttr(this.t('outdent', 'Üst seviyeye çıkar'))}" aria-label="${this.escapeAttr(this.t('outdent', 'Üst seviyeye çıkar'))}" ${!navState.canOutdent ? 'disabled' : ''}>${this.svgIcon('outdent', 13)}</button>
                    <button class="lmb-btn lmb-btn-sm" data-node-action="indent" data-id="${this.escapeAttr(item.id)}" type="button" title="${this.escapeAttr(this.t('indent', 'Alt öğe yap'))}" aria-label="${this.escapeAttr(this.t('indent', 'Alt öğe yap'))}" ${!navState.canIndent ? 'disabled' : ''}>${this.svgIcon('indent', 13)}</button>
                    <button class="lmb-btn lmb-btn-sm" data-node-action="open-move-modal" data-id="${this.escapeAttr(item.id)}" type="button">${this.svgIcon('move', 13)} ${this.escapeHtml(this.t('move_to', 'Konuma taşı...'))}</button>
                </div>
                <div class="lmb-editor-footer">
                    <label class="lmb-toggle">
                        <input type="checkbox" data-field="visible" ${item.visible ? 'checked' : ''} />
                        ${this.escapeHtml(this.t('field_visible', 'Menüde görünür'))}
                    </label>
                    <div style="display:flex;gap:6px;">
                        <button class="lmb-btn lmb-btn-sm" data-node-action="duplicate" data-id="${this.escapeAttr(item.id)}" type="button">${this.escapeHtml(this.t('duplicate', 'Kopyala'))}</button>
                        <button class="lmb-btn lmb-btn-sm lmb-btn-primary" data-node-action="close-edit" data-id="${this.escapeAttr(item.id)}" type="button">${this.escapeHtml(this.t('done', 'Tamam'))}</button>
                    </div>
                </div>
            </div>
        `;
    }

    onTreeRootClick(e) {
        const placeBtn = e.target?.closest?.('[data-place-target]');
        if (placeBtn && this.treeRootTarget.contains(placeBtn)) {
            if (placeBtn.disabled || placeBtn.getAttribute('aria-disabled') === 'true') {
                return;
            }
            e.stopPropagation();
            this.closeContextMenu();
            this.closeMenuSwitcher();
            if (!this.movingNodeId) {
                return;
            }
            const targetId = placeBtn.dataset.placeTarget;
            const pos = placeBtn.dataset.placePos;
            this.moveNodeRelativeTo(this.movingNodeId, targetId, pos);
            return;
        }

        const el = e.target?.closest?.('[data-node-action]');
        if (!el || !this.treeRootTarget.contains(el)) {
            return;
        }
        if (el.disabled || el.getAttribute('aria-disabled') === 'true') {
            return;
        }
        e.stopPropagation();
        this.closeContextMenu();
        this.closeMenuSwitcher();
        const action = el.dataset.nodeAction;
        const id = el.dataset.id;
        if (this.movingNodeId !== null && action !== 'cancel-move' && action !== 'collapse') {
            return;
        }

        if (action === 'toggle-edit') {
            if (this.openEditorId !== null && this.focusFirstInvalidEditorInput()) {
                return;
            }
            this.flushPendingSync();
            this.closeIconPickerState();
            this.editorFieldHistoryKey = null;
            this.customRolesModeForId = null;
            const opening = this.openEditorId !== id;
            this.openEditorId = opening ? id : null;
            this.renderTree(false);
            if (opening) {
                this.restoreTreeFocus(id, `[data-editor-for="${this.escapeSelector(id)}"] [data-field="label"], [data-editor-for="${this.escapeSelector(id)}"] [data-field="cssClass"]`);
            } else {
                this.restoreTreeFocus(id, `button[data-node-action="toggle-edit"][data-id="${this.escapeSelector(id)}"]`);
            }
        } else if (action === 'close-edit') {
            if (this.focusFirstInvalidEditorInput()) {
                return;
            }
            this.flushPendingSync();
            const closedId = id || this.openEditorId;
            this.closeIconPickerState();
            this.editorFieldHistoryKey = null;
            this.customRolesModeForId = null;
            this.openEditorId = null;
            this.renderTree(false);
            if (closedId) {
                this.restoreTreeFocus(closedId, `button[data-node-action="toggle-edit"][data-id="${this.escapeSelector(closedId)}"]`);
            }
        } else if (action === 'detach-dynamic') {
            this.detachDynamicNode(id, el);
        } else if (action === 'collapse') {
            if (this.lastFilterState !== null) {
                return;
            }
            if (this.collapsedIds.has(id)) {
                this.collapsedIds.delete(id);
            } else {
                this.collapsedIds.add(id);
            }
            this.renderTree(false);
            this.restoreTreeFocus(id, `[data-node-action="collapse"][data-id="${this.escapeSelector(id)}"]`);
        } else if (action === 'delete') {
            const ctx = this.findNodeContext(id);
            if (!ctx) {
                return;
            }
            const nextSiblingId = ctx.list[ctx.index + 1]?.id || ctx.list[ctx.index - 1]?.id || ctx.parent?.id || null;
            this.pushHistory();
            ctx.list.splice(ctx.index, 1);
            if (this.openEditorId && !this.findNodeContext(this.openEditorId)) {
                this.openEditorId = null;
                this.customRolesModeForId = null;
                this.closeIconPickerState();
            }
            this.renderTree();
            this.restoreTreeFocus(nextSiblingId);
        } else if (action === 'duplicate') {
            this.duplicateNodeById(id);
        } else if (action === 'indent') {
            this.indentNode(id);
        } else if (action === 'outdent') {
            this.outdentNode(id);
        } else if (action === 'start-move') {
            this.startMoveMode(id);
        } else if (action === 'cancel-move') {
            this.cancelMoveMode();
        } else if (action === 'open-move-modal') {
            this.openMoveModal(id);
        } else if (action === 'move-root-top') {
            this.moveNodeToRootEdge(id, 'top');
        } else if (action === 'move-root-bottom') {
            this.moveNodeToRootEdge(id, 'bottom');
        } else if (action === 'move-up') {
            this.moveSibling(id, -1);
        } else if (action === 'move-down') {
            this.moveSibling(id, 1);
        }
    }

    onTreeRootChange(e) {
        const cb = e.target?.closest?.('[data-bulk-check]');
        if (!cb || !this.treeRootTarget.contains(cb)) {
            return;
        }
        e.stopPropagation();
        const id = cb.dataset.bulkCheck;
        if (cb.checked) {
            this.selectedIds.add(id);
        } else {
            this.selectedIds.delete(id);
        }
        const card = this.treeRootTarget.querySelector(`[data-card-id="${this.escapeSelector(id)}"]`);
        if (card) {
            card.classList.toggle('is-bulk-selected', cb.checked);
        }
        this.renderBulkBar();
    }

    onTreeRootPointerDown(e) {
        const handle = e.target?.closest?.('[data-drag-handle]');
        if (!handle || !this.treeRootTarget.contains(handle)) {
            return;
        }
        this.onPointerDown(e, handle);
    }

    onTreeRootContextMenu(e) {
        if (this.movingNodeId !== null) {
            return;
        }
        const card = e.target?.closest?.('.lmb-node-card');
        if (!card || !this.treeRootTarget.contains(card) || e.target?.closest?.('.lmb-node-editor')) {
            return;
        }
        e.preventDefault();
        if (this.dragState) {
            this.cancelDrag();
            return;
        }
        this.openContextMenu(card.dataset.cardId, e.clientX, e.clientY);
    }

    bindTreeEvents() {
        if (!this.hasTreeRootTarget) {
            return;
        }
        const root = this.treeRootTarget;

        const editor = root.querySelector('.lmb-node-editor');
        if (editor) {
            const id = editor.dataset.editorFor;
            const ctx = this.findNodeContext(id);
            if (ctx) {
                const recordFieldHistory = (fieldKey, discrete = false) => {
                    if (discrete) {
                        this.pushHistory();
                        this.editorFieldHistoryKey = null;
                        return;
                    }
                    const sessionKey = `${id}::${fieldKey}`;
                    if (this.editorFieldHistoryKey !== sessionKey) {
                        this.pushHistory();
                        this.editorFieldHistoryKey = sessionKey;
                    } else {
                        this.dirty = true;
                        this.mutationSeq++;
                    }
                };

                editor.querySelectorAll('[data-field]').forEach((input) => {
                    const evt = input.type === 'checkbox' || input.tagName === 'SELECT' || input.type === 'datetime-local' ? 'change' : 'input';
                    input.addEventListener(evt, () => {
                        const field = input.dataset.field;
                        if (field === 'url') {
                            const rawUrl = String(input.value || '').trim();
                            if (rawUrl !== '' && !this.isSafeUrl(rawUrl)) {
                                input.classList.add('is-invalid');
                                input.setAttribute('aria-invalid', 'true');
                                this.showToast(this.t('unsafe_url', 'Geçersiz URL protokolü'));
                                return;
                            }
                            input.classList.remove('is-invalid');
                            input.removeAttribute('aria-invalid');
                        } else if (field === 'label') {
                            const rawLabel = String(input.value || '');
                            if ((ctx.node.type !== 'divider' && rawLabel.trim() === '') || /[\x00-\x1F\x7F]/.test(rawLabel)) {
                                input.classList.add('is-invalid');
                                input.setAttribute('aria-invalid', 'true');
                                return;
                            }
                            input.classList.remove('is-invalid');
                            input.removeAttribute('aria-invalid');
                        } else if (field === 'badge') {
                            if (/[\x00-\x1F\x7F]/.test(String(input.value || ''))) {
                                input.classList.add('is-invalid');
                                input.setAttribute('aria-invalid', 'true');
                                return;
                            }
                            input.classList.remove('is-invalid');
                            input.removeAttribute('aria-invalid');
                        } else if (field === 'cssClass') {
                            const rawCss = String(input.value || '').trim();
                            if (rawCss !== '' && !/^[a-zA-Z0-9_\- :\/\[\]]+$/.test(rawCss)) {
                                input.classList.add('is-invalid');
                                input.setAttribute('aria-invalid', 'true');
                                return;
                            }
                            input.classList.remove('is-invalid');
                            input.removeAttribute('aria-invalid');
                        } else if (field === 'icon') {
                            const rawIcon = String(input.value || '').trim();
                            if (rawIcon !== '' && (rawIcon.includes('..') || !/^[a-zA-Z0-9:_\- \.]+$/.test(rawIcon))) {
                                input.classList.add('is-invalid');
                                input.setAttribute('aria-invalid', 'true');
                                return;
                            }
                            input.classList.remove('is-invalid');
                            input.removeAttribute('aria-invalid');
                        }
                        let normalizedSiblingSchedule = undefined;
                        let siblingScheduleField = null;
                        if (field === 'visibleFrom' || field === 'visibleUntil') {
                            const rawCurrentVal = String(input.value || '').trim();
                            if (rawCurrentVal !== '' && !this.parseScheduleDate(rawCurrentVal, field === 'visibleUntil')) {
                                this.showToast(this.t('invalid_schedule', 'Yayın başlangıcı bitiş tarihinden sonra olamaz'));
                                input.value = this.toDateTimeLocalValue(ctx.node[field], field === 'visibleUntil');
                                return;
                            }
                            const tzSuffixRe = /(?:Z|[+-]\d{2}:\d{2})$/i;
                            siblingScheduleField = field === 'visibleFrom' ? 'visibleUntil' : 'visibleFrom';
                            const rawSibling = ctx.node[siblingScheduleField];
                            normalizedSiblingSchedule = typeof rawSibling === 'string' && tzSuffixRe.test(rawSibling.trim())
                                ? (this.toDateTimeLocalValue(rawSibling, siblingScheduleField === 'visibleUntil') || null)
                                : rawSibling;
                            const nextFrom = field === 'visibleFrom' ? (rawCurrentVal || null) : normalizedSiblingSchedule;
                            const nextUntil = field === 'visibleUntil' ? (rawCurrentVal || null) : normalizedSiblingSchedule;
                            const dFrom = this.parseScheduleDate(nextFrom);
                            const dUntil = this.parseScheduleDate(nextUntil, true);
                            if (dFrom && dUntil && dFrom > dUntil) {
                                this.showToast(this.t('invalid_schedule', 'Yayın başlangıcı bitiş tarihinden sonra olamaz'));
                                input.value = this.toDateTimeLocalValue(ctx.node[field], field === 'visibleUntil');
                                return;
                            }
                        }

                        recordFieldHistory(field, evt === 'change');
                        if (field === 'visibleFrom' || field === 'visibleUntil' || field === 'visibilityExpression' || field === 'badgeColor') {
                            ctx.node[field] = input.value ? input.value : null;
                            if (siblingScheduleField && normalizedSiblingSchedule !== ctx.node[siblingScheduleField]) {
                                ctx.node[siblingScheduleField] = normalizedSiblingSchedule;
                            }
                        } else {
                            ctx.node[field] = input.type === 'checkbox' ? input.checked : input.value;
                        }
                        if (field === 'badgeVariant') {
                            const colorInput = editor.querySelector('[data-badge-color-input]');
                            if (colorInput) {
                                colorInput.hidden = ctx.node.badgeVariant !== 'custom';
                                if (ctx.node.badgeVariant === 'custom' && !ctx.node.badgeColor) {
                                    ctx.node.badgeColor = colorInput.value || '#4f46e5';
                                }
                            }
                        }
                        const card = root.querySelector(`[data-card-id="${this.escapeSelector(id)}"]`);
                        if (card) {
                            if (field === 'label') {
                                const titleEl = card.querySelector('.lmb-node-title');
                                if (titleEl) {
                                    titleEl.textContent = ctx.node.label;
                                    titleEl.title = ctx.node.label;
                                }
                            }
                            if (field === 'url') {
                                const urlEl = card.querySelector('.lmb-node-url');
                                if (urlEl) {
                                    urlEl.textContent = ctx.node.url;
                                }
                            }
                            if (field === 'badge' || field === 'badgeVariant' || field === 'badgeColor') {
                                const slot = card.querySelector('[data-badge-slot]');
                                if (slot) {
                                    slot.innerHTML = this.renderBadgeHTML(ctx.node);
                                }
                            }
                            if (field === 'icon') {
                                const livePreview = editor.querySelector('[data-icon-live-preview]');
                                const previewHtml = this.renderIconPreview(ctx.node.icon || '', 15);
                                if (livePreview) {
                                    livePreview.innerHTML = previewHtml || this.svgIcon('sparkles', 14);
                                }
                                const cardIconSlot = card.querySelector('[data-card-icon-slot]');
                                if (cardIconSlot) {
                                    const smallHtml = ctx.node.icon ? this.renderIconPreview(ctx.node.icon, 13) : '';
                                    cardIconSlot.innerHTML = smallHtml;
                                    cardIconSlot.hidden = !smallHtml;
                                }
                                this.updateIconLockSlot(editor, ctx.node.icon || '');
                                this.scheduleIconLivePreview(ctx.node.icon || '', livePreview, cardIconSlot, input);
                            }
                            if (field === 'visibleFrom' || field === 'visibleUntil') {
                                const scheduleSlot = card.querySelector('[data-schedule-slot]');
                                if (scheduleSlot) {
                                    const scheduled = Boolean(ctx.node.visibleFrom || ctx.node.visibleUntil);
                                    scheduleSlot.innerHTML = scheduled
                                        ? `<span class="lmb-badge-count" title="${this.escapeAttr(this.t('scheduled_badge', 'Zamanlı'))}">${this.svgIcon('clock', 11)}</span>`
                                        : '';
                                }
                                this.renderFilterPills();
                                this.updateMetaUI();
                                this.syncHiddenInput();
                                return;
                            }
                            if (
                                field === 'visible'
                                || field === 'dynamic'
                                || field === 'hideOnMobile'
                                || field === 'hideOnDesktop'
                                || field === 'syncLabel'
                                || field === 'syncBadge'
                            ) {
                                const refocusField = field;
                                this.renderTree();
                                this.scheduleFocus(() => {
                                    const refocusEl = this.hasTreeRootTarget
                                        ? this.treeRootTarget.querySelector(`.lmb-node-editor[data-editor-for="${this.escapeSelector(id)}"] [data-field="${this.escapeSelector(refocusField)}"]`)
                                        : null;
                                    if (refocusEl) {
                                        refocusEl.focus();
                                    } else {
                                        this.restoreTreeFocus(id);
                                    }
                                });
                                return;
                            }
                        }
                        this.updateMetaUI();
                        if (evt === 'change') {
                            this.syncHiddenInput();
                        } else {
                            this.scheduleHiddenInputSync();
                        }
                    });

                    if (evt === 'input') {
                        input.addEventListener('blur', () => {
                            this.editorFieldHistoryKey = null;
                            this.flushPendingSync();
                            if (input.classList.contains('is-invalid')) {
                                return;
                            }
                            if (input.dataset.field === 'label') {
                                this.renderInsertTargetOptions();
                                this.renderStaleBanner();
                            }
                            if (input.dataset.field === 'url') {
                                const diag = this.computeTreeDiagnostics(this.items);
                                this.duplicateKeys = diag.duplicateKeys;
                                this.renderFilterPills(diag.statusCounts);
                            }
                        });
                    }
                });

                editor.querySelector('[data-toggle-icon-picker]')?.addEventListener('click', (e) => {
                    e.stopPropagation();
                    if (this.iconPickerOpen) {
                        this.closeIconPickerState();
                    } else {
                        this.iconPickerOpen = true;
                        this.iconPickerQuery = '';
                        this.iconPickerState.items = [];
                        this.iconPickerState.error = false;
                    }
                    this.renderTree(false);
                    if (this.iconPickerOpen) {
                        this.scheduleFocus(() => {
                            if (this.hasTreeRootTarget) {
                                this.treeRootTarget.querySelector('[data-icon-search]')?.focus();
                            }
                        });
                    } else {
                        this.restoreTreeFocus(id, `[data-editor-for="${this.escapeSelector(id)}"] [data-toggle-icon-picker]`);
                    }
                });

                this.bindLockIconButton(editor);

                const iconSearch = editor.querySelector('[data-icon-search]');
                if (iconSearch) {
                    iconSearch.addEventListener('input', () => {
                        this.iconPickerQuery = iconSearch.value || '';
                        if (this.useServerIconPicker()) {
                            clearTimeout(this.iconSearchTimer);
                            this.iconSearchTimer = setTimeout(() => {
                                this.fetchIcons();
                            }, 250);
                            return;
                        }
                        const grid = editor.querySelector('[data-icon-picker-grid]');
                        if (grid) {
                            grid.innerHTML = this.renderIconPickerGridHTML(ctx.node.icon || '');
                            this.bindIconPickerGridClicks(editor, ctx);
                        }
                    });
                }
                this.bindIconPickerControls(editor);
                this.bindIconPickerGridClicks(editor, ctx);

                editor.querySelector('[data-clear-icon]')?.addEventListener('click', () => {
                    this.pushHistory();
                    ctx.node.icon = null;
                    this.closeIconPickerState();
                    this.renderTree();
                    this.restoreTreeFocus(id, `[data-editor-for="${this.escapeSelector(id)}"] [data-toggle-icon-picker]`);
                });

                const accessSelect = editor.querySelector('[data-access-preset]');
                const customRolesWrap = editor.querySelector('[data-custom-roles-wrap]');
                const customRolesInput = editor.querySelector('[data-custom-roles]');
                if (accessSelect) {
                    accessSelect.addEventListener('change', () => {
                        this.pushHistory();
                        const preset = accessSelect.value;
                        this.customRolesModeForId = preset === 'custom' ? id : null;
                        if (customRolesWrap) {
                            customRolesWrap.hidden = preset !== 'custom';
                        }
                        if (preset === 'everyone') {
                            ctx.node.roles = [];
                        } else if (preset === 'auth') {
                            ctx.node.roles = ['IS_AUTHENTICATED_FULLY'];
                        } else if (preset === 'guest') {
                            ctx.node.roles = ['IS_GUEST'];
                        } else if (preset === 'admin') {
                            ctx.node.roles = ['ROLE_ADMIN'];
                        } else if (preset === 'custom' && customRolesInput) {
                            const parsed = customRolesInput.value.split(',').map((r) => r.trim().toUpperCase()).filter((r) => /^[A-Z][A-Z0-9_]{1,63}$/.test(r)).slice(0, 20);
                            ctx.node.roles = parsed;
                        }
                        if (customRolesInput && preset !== 'custom') {
                            customRolesInput.value = ctx.node.roles.join(', ');
                        }
                        this.renderTree();
                        if (preset === 'custom') {
                            this.scheduleFocus(() => {
                                if (this.hasTreeRootTarget) {
                                    this.treeRootTarget.querySelector(`.lmb-node-editor[data-editor-for="${this.escapeSelector(id)}"] [data-custom-roles]`)?.focus();
                                }
                            });
                        }
                    });
                }
                if (customRolesInput) {
                    const syncRolesSlot = () => {
                        const card = root.querySelector(`[data-card-id="${this.escapeSelector(id)}"]`);
                        const rolesSlot = card?.querySelector('[data-roles-slot]');
                        if (rolesSlot) {
                            rolesSlot.innerHTML = ctx.node.roles.length > 0
                                ? `<span class="lmb-badge-count" title="${this.escapeAttr(ctx.node.roles.join(', '))}">${this.svgIcon('lock', 11)}</span>`
                                : '';
                        }
                    };
                    customRolesInput.addEventListener('input', () => {
                        recordFieldHistory('roles');
                        ctx.node.roles = customRolesInput.value.split(',').map((r) => r.trim().toUpperCase()).filter((r) => /^[A-Z][A-Z0-9_]{1,63}$/.test(r)).slice(0, 20);
                        syncRolesSlot();
                        this.updateMetaUI();
                        this.scheduleHiddenInputSync();
                    });
                    customRolesInput.addEventListener('blur', () => {
                        this.editorFieldHistoryKey = null;
                        customRolesInput.value = ctx.node.roles.join(', ');
                        syncRolesSlot();
                        this.flushPendingSync();
                    });
                }

                editor.querySelectorAll('[data-extra-field]').forEach((input) => {
                    const extraType = input.dataset.extraType || 'text';
                    const evt = extraType === 'checkbox' || extraType === 'select' || input.tagName === 'SELECT' ? 'change' : 'input';
                    input.addEventListener(evt, () => {
                        const key = input.dataset.extraField;
                        if (!key || FORBIDDEN_MAP_KEYS.has(key.toLowerCase())) {
                            return;
                        }
                        const isUrlOrImage = key === 'bannerUrl' || key === 'bannerImage' || extraType === 'url' || extraType === 'image';
                        if (isUrlOrImage && String(input.value || '').trim() !== '') {
                            const isImageField = key === 'bannerImage' || extraType === 'image';
                            const urlValid = this.isSafeUrl(input.value, {
                                allowRelative: true,
                                allowMailtoTel: !isImageField,
                                allowFragmentOnly: !isImageField,
                            });
                            if (!urlValid) {
                                input.classList.add('is-invalid');
                                input.setAttribute('aria-invalid', 'true');
                                this.showToast(this.t('unsafe_url', 'Geçersiz URL protokolü'));
                                return;
                            }
                            input.classList.remove('is-invalid');
                            input.removeAttribute('aria-invalid');
                        } else {
                            input.classList.remove('is-invalid');
                            input.removeAttribute('aria-invalid');
                        }
                        recordFieldHistory(`extra:${key}`, evt === 'change');
                        if (extraType !== 'checkbox') {
                            const sanitizedExtraInput = isUrlOrImage
                                ? String(input.value || '').slice(0, 2048)
                                : String(input.value || '').replace(/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]+/g, '').slice(0, 4096);
                            if (input.value !== sanitizedExtraInput) {
                                input.value = sanitizedExtraInput;
                            }
                        }
                        ctx.node.extra = ctx.node.extra && typeof ctx.node.extra === 'object' && !Array.isArray(ctx.node.extra) ? ctx.node.extra : {};
                        if (extraType === 'checkbox') {
                            if (input.checked) {
                                ctx.node.extra[key] = true;
                            } else {
                                delete ctx.node.extra[key];
                            }
                        } else if (String(input.value || '').trim() === '') {
                            delete ctx.node.extra[key];
                        } else {
                            ctx.node.extra[key] = isUrlOrImage ? String(input.value).trim() : input.value;
                        }
                        if (key === 'bannerImage' || extraType === 'image') {
                            this.refreshMediaFieldPreview(editor, key, ctx.node.extra[key] ?? '');
                        }
                        this.updateMetaUI();
                        if (evt === 'change') {
                            this.syncHiddenInput();
                        } else {
                            this.scheduleHiddenInputSync();
                        }
                    });
                    if (evt === 'input') {
                        input.addEventListener('blur', () => {
                            this.editorFieldHistoryKey = null;
                            this.flushPendingSync();
                        });
                    }
                });

                editor.querySelectorAll('[data-media-thumb]').forEach((thumb) => {
                    this.bindMediaThumbErrorFallback(thumb);
                });

                editor.querySelectorAll('[data-pick-media]').forEach((btn) => {
                    btn.addEventListener('click', (e) => {
                        e.preventDefault();
                        e.stopPropagation();
                        this.openFileManagerPicker(btn.dataset.pickMedia, editor, ctx, btn);
                    });
                });

                editor.querySelectorAll('[data-clear-media]').forEach((btn) => {
                    btn.addEventListener('click', (e) => {
                        e.preventDefault();
                        e.stopPropagation();
                        const fieldKey = btn.dataset.clearMedia;
                        if (!fieldKey || FORBIDDEN_MAP_KEYS.has(String(fieldKey).toLowerCase())) {
                            return;
                        }
                        const targetInput = editor.querySelector(`[data-extra-field="${this.escapeSelector(fieldKey)}"]`);
                        this.pushHistory();
                        this.editorFieldHistoryKey = null;
                        ctx.node.extra = ctx.node.extra && typeof ctx.node.extra === 'object' && !Array.isArray(ctx.node.extra) ? ctx.node.extra : {};
                        delete ctx.node.extra[fieldKey];
                        if (targetInput) {
                            targetInput.value = '';
                            targetInput.classList.remove('is-invalid');
                            targetInput.removeAttribute('aria-invalid');
                        }
                        this.refreshMediaFieldPreview(editor, fieldKey, '');
                        this.updateMetaUI();
                        this.syncHiddenInput();
                    });
                });

                editor.querySelectorAll('[data-attr-field]').forEach((input) => {
                    input.addEventListener('input', () => {
                        const key = input.dataset.attrField;
                        if (!key || FORBIDDEN_MAP_KEYS.has(key.toLowerCase())) {
                            return;
                        }
                        recordFieldHistory(`attr:${key}`);
                        ctx.node.attributes = ctx.node.attributes && typeof ctx.node.attributes === 'object' && !Array.isArray(ctx.node.attributes) ? ctx.node.attributes : {};
                        const cleanedAttrVal = String(input.value || '').replace(/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]+/g, '').slice(0, 512);
                        if (cleanedAttrVal.trim() === '') {
                            delete ctx.node.attributes[key];
                        } else {
                            ctx.node.attributes[key] = cleanedAttrVal;
                            if (input.value !== cleanedAttrVal) {
                                input.value = cleanedAttrVal;
                            }
                        }
                        this.updateMetaUI();
                        this.scheduleHiddenInputSync();
                    });
                    input.addEventListener('blur', () => {
                        this.editorFieldHistoryKey = null;
                        this.flushPendingSync();
                    });
                });

                editor.querySelectorAll('[data-rel-token]').forEach((cb) => {
                    cb.addEventListener('change', () => {
                        this.pushHistory();
                        ctx.node.attributes = ctx.node.attributes && typeof ctx.node.attributes === 'object' && !Array.isArray(ctx.node.attributes) ? ctx.node.attributes : {};
                        const managed = new Set(['nofollow', 'sponsored', 'ugc']);
                        const kept = String(ctx.node.attributes.rel || '')
                            .split(/\s+/)
                            .filter((t) => t && !managed.has(t.toLowerCase()));
                        const checkedSeo = Array.from(editor.querySelectorAll('[data-rel-token]:checked')).map((el) => el.dataset.relToken);
                        const tokens = [...kept, ...checkedSeo];
                        if (tokens.length === 0) {
                            delete ctx.node.attributes.rel;
                        } else {
                            ctx.node.attributes.rel = tokens.join(' ');
                        }
                        this.updateMetaUI();
                        this.syncHiddenInput();
                    });
                });
            }
        }
    }

    /* ---------------- Pointer Drag & Drop Engine ---------------- */
    onPointerDown(e, handleEl = null) {
        if (e.isPrimary === false || e.button !== 0 || this.dragState || this.movingNodeId !== null || !this.hasTreeRootTarget) {
            return;
        }
        const handle = handleEl || e.currentTarget;
        const id = handle?.dataset?.dragHandle;
        if (!id) {
            return;
        }
        e.preventDefault();
        this.closeContextMenu();
        this.closeMenuSwitcher();
        const ctx = this.findNodeContext(id);
        if (!ctx) {
            return;
        }

        if (this.openEditorId !== null) {
            if (this.focusFirstInvalidEditorInput()) {
                return;
            }
            const prevEditorId = this.openEditorId;
            this.flushPendingSync();
            this.closeIconPickerState();
            this.customRolesModeForId = null;
            this.openEditorId = null;
            this.treeRootTarget.querySelector(`button[data-node-action="toggle-edit"][data-id="${this.escapeSelector(prevEditorId)}"]`)?.setAttribute('aria-expanded', 'false');
            this.treeRootTarget.querySelector('.lmb-node-editor')?.remove();
            this.renderInsertTargetOptions();
            this.renderStaleBanner();
            const diagOnDrag = this.computeTreeDiagnostics(this.items);
            this.duplicateKeys = diagOnDrag.duplicateKeys;
            this.renderFilterPills(diagOnDrag.statusCounts);
        }

        const cardEl = this.treeRootTarget.querySelector(`[data-card-id="${this.escapeSelector(id)}"]`);
        const ghost = document.createElement('div');
        ghost.className = 'lmb-drag-ghost';
        ghost.innerHTML = `${this.svgIcon('grip', 14)} <span>${this.escapeHtml(this.displayLabel(ctx.node))}</span>`;
        this.element.appendChild(ghost);
        const ghostOrigin = typeof ghost.getBoundingClientRect === 'function'
            ? ghost.getBoundingClientRect()
            : { left: 0, top: 0 };

        if (cardEl) {
            cardEl.classList.add('is-dragging-source');
        }

        try {
            handle.setPointerCapture?.(e.pointerId);
        } catch {
            // Pointer capture may fail for synthetic events or detached targets.
        }

        this.dragState = {
            id,
            pointerId: e.pointerId,
            handle,
            node: ctx.node,
            subtreeDepth: this.treeIndex?.subtreeDepthById?.get(ctx.node.id) || this.getSubtreeDepth(ctx.node),
            ghost,
            ghostOriginX: ghostOrigin.left || 0,
            ghostOriginY: ghostOrigin.top || 0,
            hoveredCard: null,
            isRtl: getComputedStyle(this.element).direction === 'rtl',
            scrollContainer: this.findScrollContainer(this.treeRootTarget),
            targetId: null,
            position: null,
            valid: false,
        };

        this.moveGhost(e.clientX, e.clientY);
        window.addEventListener('pointermove', this.boundPointerMove);
        window.addEventListener('pointerup', this.boundPointerUp);
        window.addEventListener('pointercancel', this.boundPointerCancel);
    }

    onPointerMove(e) {
        if (!this.dragState || (this.dragState.pointerId !== undefined && e.pointerId !== this.dragState.pointerId)) {
            return;
        }
        if (e.pointerType === 'mouse' && e.buttons === 0) {
            this.cancelDrag();
            return;
        }
        this.lastPointerEvent = { clientX: e.clientX, clientY: e.clientY };

        if (this.dragRafId !== null) {
            return;
        }
        this.dragRafId = requestAnimationFrame(() => {
            this.dragRafId = null;
            if (!this.dragState || !this.lastPointerEvent) {
                return;
            }
            const { clientX, clientY } = this.lastPointerEvent;
            this.moveGhost(clientX, clientY);
            this.updateAutoScroll(clientY);
            this.evaluateDropTarget(clientX, clientY);
        });
    }

    findScrollContainer(startEl) {
        if (typeof window === 'undefined' || typeof window.getComputedStyle !== 'function') {
            return null;
        }
        let el = startEl?.parentElement || null;
        const docBody = typeof document !== 'undefined' ? document.body : null;
        const docEl = typeof document !== 'undefined' ? document.documentElement : null;
        while (el && el !== docBody && el !== docEl) {
            const style = window.getComputedStyle(el);
            if (/(auto|scroll|overlay)/.test(style.overflowY || '') && el.scrollHeight > el.clientHeight + 2) {
                return el;
            }
            el = el.parentElement;
        }
        return null;
    }

    computeAutoScrollDeltas(clientY) {
        const threshold = 90;
        let containerDelta = 0;
        let windowDelta = 0;
        const sc = this.dragState?.scrollContainer;
        if (sc && typeof sc.getBoundingClientRect === 'function') {
            const rect = sc.getBoundingClientRect();
            const topEdge = Math.max(0, rect.top);
            const bottomEdge = Math.min(window.innerHeight, rect.bottom);
            if (clientY >= topEdge - 24 && clientY < topEdge + threshold && sc.scrollTop > 0) {
                const dist = Math.min(threshold, topEdge + threshold - clientY);
                containerDelta = -Math.ceil((dist / threshold) * 18);
            } else if (clientY <= bottomEdge + 24 && clientY > bottomEdge - threshold && sc.scrollTop + sc.clientHeight < sc.scrollHeight - 1) {
                const dist = Math.min(threshold, clientY - (bottomEdge - threshold));
                containerDelta = Math.ceil((dist / threshold) * 18);
            }
        }
        if (typeof window !== 'undefined') {
            const scrollY = window.scrollY || window.pageYOffset || 0;
            const maxScrollY = Math.max(0, (document.documentElement?.scrollHeight || 0) - window.innerHeight);
            if (clientY < threshold && scrollY > 0) {
                windowDelta = -Math.ceil(((threshold - clientY) / threshold) * 18);
            } else if (clientY > window.innerHeight - threshold && scrollY < maxScrollY - 1) {
                windowDelta = Math.ceil(((clientY - (window.innerHeight - threshold)) / threshold) * 18);
            }
        }
        return { containerDelta, windowDelta };
    }

    updateAutoScroll(clientY) {
        const { containerDelta, windowDelta } = this.computeAutoScrollDeltas(clientY);
        if (containerDelta !== 0 || windowDelta !== 0) {
            this.startAutoScroll();
        } else {
            this.stopAutoScroll();
        }
    }

    startAutoScroll() {
        if (this.autoScrollRafId !== null) {
            return;
        }
        const step = () => {
            if (!this.dragState || !this.lastPointerEvent) {
                this.autoScrollRafId = null;
                return;
            }
            const { containerDelta, windowDelta } = this.computeAutoScrollDeltas(this.lastPointerEvent.clientY);
            if (containerDelta === 0 && windowDelta === 0) {
                this.autoScrollRafId = null;
                return;
            }
            if (containerDelta !== 0 && this.dragState.scrollContainer) {
                this.dragState.scrollContainer.scrollTop += containerDelta;
            }
            if (windowDelta !== 0) {
                window.scrollBy(0, windowDelta);
            }
            this.evaluateDropTarget(this.lastPointerEvent.clientX, this.lastPointerEvent.clientY);
            this.autoScrollRafId = requestAnimationFrame(step);
        };
        this.autoScrollRafId = requestAnimationFrame(step);
    }

    stopAutoScroll() {
        if (this.autoScrollRafId !== null) {
            cancelAnimationFrame(this.autoScrollRafId);
            this.autoScrollRafId = null;
        }
    }

    evaluateDropTarget(clientX, clientY) {
        if (!this.dragState || !this.hasTreeRootTarget) {
            return;
        }
        const cards = this.dragState.cards || (this.dragState.cards = Array.from(this.treeRootTarget.querySelectorAll('.lmb-node-card')));
        // O(1) hit-test fast path via elementFromPoint before falling back to bounded rect scan.
        let hovered = null;
        let hoveredRect = null;
        if (typeof document !== 'undefined' && typeof document.elementFromPoint === 'function') {
            const directCard = document.elementFromPoint(clientX, clientY)?.closest?.('.lmb-node-card');
            if (directCard && this.treeRootTarget.contains(directCard)) {
                hovered = directCard;
                hoveredRect = directCard.getBoundingClientRect();
            }
        }
        if (!hovered) {
            for (let i = 0; i < cards.length; i++) {
                const r = cards[i].getBoundingClientRect();
                if (clientY >= r.top - 4 && clientY <= r.bottom + 4 && clientX >= r.left - 40 && clientX <= r.right + 40) {
                    hovered = cards[i];
                    hoveredRect = r;
                    break;
                }
            }
        }

        this.clearDropClasses();
        this.dragState.targetId = null;
        this.dragState.position = null;
        this.dragState.valid = false;

        if (!hovered || !hoveredRect) {
            return;
        }

        const targetId = hovered.dataset.cardId;
        if (this.isDescendant(targetId, this.dragState.node)) {
            return;
        }

        const targetNode = this.treeIndex?.byId?.get(targetId);
        const targetDepth = this.treeIndex?.depthById?.get(targetId);
        const targetCtx = targetNode && targetDepth
            ? { node: targetNode, depth: targetDepth }
            : this.findNodeContext(targetId);
        if (!targetCtx) {
            return;
        }

        const relY = (clientY - hoveredRect.top) / Math.max(1, hoveredRect.height);
        const isRtl = this.dragState.isRtl;
        const draggedIndent = isRtl ? (hoveredRect.right - clientX) > 95 : (clientX - hoveredRect.left) > 95;

        let pos = 'inside';
        if (targetCtx.node.type === 'divider') {
            pos = relY < 0.5 ? 'before' : 'after';
        } else if (relY < 0.28) {
            pos = 'before';
        } else if (relY > 0.72 && !draggedIndent) {
            pos = 'after';
        }

        const resultingDepth = (pos === 'inside' ? targetCtx.depth : targetCtx.depth - 1) + this.dragState.subtreeDepth;
        const allowed = resultingDepth <= this.maxDepthValue;

        this.dragState.targetId = targetId;
        this.dragState.position = pos;
        this.dragState.valid = allowed;
        this.dragState.hoveredCard = hovered;
        hovered.classList.add(allowed ? `drop-${pos}` : 'drop-forbidden');
    }

    cancelDrag() {
        if (!this.dragState) {
            return;
        }
        this.stopAutoScroll();
        if (this.dragRafId !== null) {
            cancelAnimationFrame(this.dragRafId);
            this.dragRafId = null;
        }
        window.removeEventListener('pointermove', this.boundPointerMove);
        window.removeEventListener('pointerup', this.boundPointerUp);
        window.removeEventListener('pointercancel', this.boundPointerCancel);
        try {
            this.dragState.handle?.releasePointerCapture?.(this.dragState.pointerId);
        } catch {
            // Ignore if capture was already released.
        }
        this.dragState.ghost.remove();
        this.clearDropClasses();
        if (this.hasTreeRootTarget) {
            this.treeRootTarget.querySelectorAll('.is-dragging-source').forEach((el) => el.classList.remove('is-dragging-source'));
        }
        this.dragState = null;
        this.lastPointerEvent = null;
    }

    onPointerUp(e) {
        if (!this.dragState) {
            return;
        }
        if (e && this.dragState.pointerId !== undefined && e.pointerId !== undefined && e.pointerId !== this.dragState.pointerId) {
            return;
        }
        this.stopAutoScroll();
        if (this.dragRafId !== null) {
            cancelAnimationFrame(this.dragRafId);
            this.dragRafId = null;
        }
        if (this.lastPointerEvent !== null && e && typeof e.clientX === 'number' && typeof e.clientY === 'number') {
            this.evaluateDropTarget(e.clientX, e.clientY);
        }
        window.removeEventListener('pointermove', this.boundPointerMove);
        window.removeEventListener('pointerup', this.boundPointerUp);
        window.removeEventListener('pointercancel', this.boundPointerCancel);
        try {
            this.dragState.handle?.releasePointerCapture?.(this.dragState.pointerId);
        } catch {
            // Ignore if capture was already released.
        }

        this.dragState.ghost.remove();
        this.clearDropClasses();
        if (this.hasTreeRootTarget) {
            this.treeRootTarget.querySelectorAll('.is-dragging-source').forEach((el) => el.classList.remove('is-dragging-source'));
        }

        const { valid, id, targetId, position } = this.dragState;
        this.dragState = null;
        this.lastPointerEvent = null;

        if (valid && targetId && position) {
            this.moveNodeRelativeTo(id, targetId, position);
        }
    }

    onBeforeUnload(e) {
        this.flushPendingSync();
        if (this.dirty && this.saveUrlValue && !this.hasHiddenInputTarget) {
            e.preventDefault();
            e.returnValue = '';
        }
    }

    onDocumentClick(e) {
        if (this.hasContextMenuTarget && !this.contextMenuTarget.hidden && !this.contextMenuTarget.contains(e.target)) {
            this.closeContextMenu();
        }
        if (this.menuSwitcherOpen && this.hasMenuBarTarget && !this.menuBarTarget.querySelector('[data-menu-switcher]')?.contains(e.target)) {
            this.closeMenuSwitcher();
        }
    }

    onContextDismiss(e) {
        if (e.type === 'scroll' && this.hasContextMenuTarget && this.contextMenuTarget.contains(e.target)) {
            return;
        }
        if (
            e.type === 'contextmenu'
            && this.element.contains(e.target)
            && e.target?.closest?.('.lmb-node-card')
            && !e.target?.closest?.('.lmb-node-editor')
        ) {
            return;
        }
        this.closeContextMenu();
    }

    onKeyDown(e) {
        if (typeof document !== 'undefined' && document.querySelector?.('dialog.liveux-fm-dialog[open]')) {
            return;
        }
        if (e.key === 'Escape') {
            const activeRoot = document.activeElement?.closest?.('.lmb-root');
            if (activeRoot && activeRoot !== this.element && !this.dragState) {
                return;
            }
            if (this.menuSwitcherOpen) {
                e.preventDefault();
                e.stopImmediatePropagation();
                this.closeMenuSwitcher(true);
                return;
            }
            if (this.hasContextMenuTarget && !this.contextMenuTarget.hidden) {
                e.preventDefault();
                e.stopImmediatePropagation();
                this.closeContextMenu(true);
                return;
            }
            if (this.dragState) {
                e.preventDefault();
                e.stopImmediatePropagation();
                this.cancelDrag();
                return;
            }
            if (this.moveModalNodeId) {
                e.preventDefault();
                e.stopImmediatePropagation();
                this.closeMoveModal();
                return;
            }
            if (this.hasUtilityModalTarget && !this.utilityModalTarget.hidden) {
                e.preventDefault();
                e.stopImmediatePropagation();
                this.closeUtilityModal();
                return;
            }
            if (this.movingNodeId) {
                e.preventDefault();
                e.stopImmediatePropagation();
                this.cancelMoveMode();
                return;
            }
            if (this.iconPickerOpen) {
                e.preventDefault();
                e.stopImmediatePropagation();
                const restoreEditorId = this.openEditorId;
                this.closeIconPickerState();
                this.renderTree(false);
                if (restoreEditorId) {
                    this.scheduleFocus(() => {
                        if (this.hasTreeRootTarget) {
                            this.treeRootTarget.querySelector(`.lmb-node-editor[data-editor-for="${this.escapeSelector(restoreEditorId)}"] [data-toggle-icon-picker]`)?.focus();
                        }
                    });
                }
                return;
            }
            const activeInvalidInput = document.activeElement;
            if (
                activeInvalidInput?.classList?.contains?.('is-invalid')
                && this.hasTreeRootTarget
                && this.treeRootTarget.contains(activeInvalidInput)
            ) {
                const editorEl = activeInvalidInput.closest?.('.lmb-node-editor');
                const editorNodeId = editorEl?.dataset?.editorFor;
                const ctx = editorNodeId ? this.findNodeContext(editorNodeId) : null;
                if (ctx) {
                    e.preventDefault();
                    e.stopImmediatePropagation();
                    const field = activeInvalidInput.dataset?.field;
                    const extraKey = activeInvalidInput.dataset?.extraField;
                    if (field) {
                        activeInvalidInput.value = String(ctx.node[field] ?? '');
                    } else if (extraKey) {
                        const rawExtra = ctx.node.extra && typeof ctx.node.extra === 'object' ? ctx.node.extra[extraKey] : '';
                        activeInvalidInput.value = rawExtra === null || rawExtra === undefined || rawExtra === false ? '' : String(rawExtra);
                    }
                    activeInvalidInput.classList.remove('is-invalid');
                    activeInvalidInput.removeAttribute('aria-invalid');
                    return;
                }
            }
        }
        if (this.moveModalNodeId || (this.hasUtilityModalTarget && !this.utilityModalTarget.hidden)) {
            if ((e.ctrlKey || e.metaKey) && e.key.toLowerCase() === 's') {
                e.preventDefault();
            }
            return;
        }
        const activeEl = document.activeElement;
        const activeTag = activeEl?.tagName;
        const isFormField = ['INPUT', 'TEXTAREA', 'SELECT'].includes(activeTag) || Boolean(activeEl?.isContentEditable);
        if (e.key === '/' && !e.ctrlKey && !e.metaKey && !e.altKey && !isFormField && this.hasTreeSearchInputTarget) {
            if (
                !this.menuSwitcherOpen
                && !(this.hasContextMenuTarget && !this.contextMenuTarget.hidden)
                && !document.querySelector('.lmb-modal-backdrop:not([hidden])')
                && (!activeEl || activeEl === document.body || this.element.contains(activeEl))
            ) {
                e.preventDefault();
                this.treeSearchInputTarget.focus();
                this.treeSearchInputTarget.select();
                return;
            }
        }
        // Scope keyboard shortcuts strictly to the focused MenuBuilder instance (prevents multi-instance collisions).
        if (!activeEl || !this.element.contains(activeEl)) {
            return;
        }
        if ((e.ctrlKey || e.metaKey) && e.key.toLowerCase() === 's') {
            if (this.saveUrlValue && !this.hasHiddenInputTarget) {
                e.preventDefault();
                this.save();
            }
            return;
        }
        const activeCard = activeEl.closest?.('.lmb-node-card');
        if (e.altKey && activeCard && !isFormField && this.movingNodeId === null && !this.dragState && !e.ctrlKey && !e.metaKey) {
            const nodeId = activeCard.dataset.cardId;
            const isRtl = getComputedStyle(this.element).direction === 'rtl';
            if (e.key === 'ArrowRight') {
                e.preventDefault();
                if (isRtl) {
                    this.outdentNode(nodeId);
                } else {
                    this.indentNode(nodeId);
                }
                return;
            }
            if (e.key === 'ArrowLeft') {
                e.preventDefault();
                if (isRtl) {
                    this.indentNode(nodeId);
                } else {
                    this.outdentNode(nodeId);
                }
                return;
            }
            if (e.key === 'ArrowUp') {
                e.preventDefault();
                this.moveSibling(nodeId, -1);
                return;
            }
            if (e.key === 'ArrowDown') {
                e.preventDefault();
                this.moveSibling(nodeId, 1);
                return;
            }
            if (e.key === 'Home') {
                e.preventDefault();
                this.moveSiblingEdge(nodeId, 'top');
                return;
            }
            if (e.key === 'End') {
                e.preventDefault();
                this.moveSiblingEdge(nodeId, 'bottom');
                return;
            }
            if (e.key.toLowerCase() === 'm') {
                e.preventDefault();
                this.openMoveModal(nodeId);
                return;
            }
        }
        if ((e.ctrlKey || e.metaKey) && !isFormField) {
            const lowerKey = e.key.toLowerCase();
            if (lowerKey === 'z') {
                e.preventDefault();
                if (e.shiftKey) {
                    this.redo();
                } else {
                    this.undo();
                }
            } else if (lowerKey === 'y') {
                e.preventDefault();
                this.redo();
            }
        }
    }

    /* ---------------- Helpers ---------------- */
    indentNode(id) {
        if (this.lastFilterState !== null) {
            return;
        }
        const ctx = this.findNodeContext(id);
        if (!ctx || ctx.index === 0) {
            return;
        }
        const prev = ctx.list[ctx.index - 1];
        if (prev.type === 'divider') {
            return;
        }
        if (ctx.depth + this.getSubtreeDepth(ctx.node) > this.maxDepthValue) {
            this.showToast(this.t('max_depth_reached', 'Maksimum derinlik sınırı'));
            return;
        }
        this.pushHistory();
        ctx.list.splice(ctx.index, 1);
        prev.children = prev.children || [];
        prev.children.push(ctx.node);
        this.collapsedIds.delete(prev.id);
        this.renderTree();
        if (this.hasTreeRootTarget) {
            this.treeRootTarget.querySelector(`[data-card-id="${this.escapeSelector(id)}"]`)?.focus();
        }
    }

    outdentNode(id) {
        const ctx = this.findNodeContext(id);
        if (!ctx || !ctx.parent) {
            return;
        }
        const parentCtx = this.findNodeContext(ctx.parent.id);
        if (!parentCtx) {
            return;
        }
        this.pushHistory();
        ctx.list.splice(ctx.index, 1);
        parentCtx.list.splice(parentCtx.index + 1, 0, ctx.node);
        this.renderTree();
        if (this.hasTreeRootTarget) {
            this.treeRootTarget.querySelector(`[data-card-id="${this.escapeSelector(id)}"]`)?.focus();
        }
    }

    moveSibling(id, delta) {
        if (this.lastFilterState !== null) {
            return;
        }
        const ctx = this.findNodeContext(id);
        if (!ctx) {
            return;
        }
        const targetIndex = ctx.index + delta;
        if (targetIndex < 0 || targetIndex >= ctx.list.length) {
            return;
        }
        this.pushHistory();
        const [moved] = ctx.list.splice(ctx.index, 1);
        ctx.list.splice(targetIndex, 0, moved);
        this.renderTree();
        if (this.hasTreeRootTarget) {
            this.treeRootTarget.querySelector(`[data-card-id="${this.escapeSelector(id)}"]`)?.focus();
        }
    }

    captureHealthSnapshot() {
        return {
            brokenIds: Array.from(this.brokenIds || []),
            staleLabels: this.staleLabels && typeof this.staleLabels === 'object' && !Array.isArray(this.staleLabels)
                ? structuredClone(this.staleLabels)
                : {},
        };
    }

    restoreHealthSnapshot(snap) {
        if (!snap || typeof snap !== 'object') {
            return;
        }
        this.brokenIds = new Set(Array.isArray(snap.brokenIds) ? snap.brokenIds.map(String) : []);
        this.staleLabels = snap.staleLabels && typeof snap.staleLabels === 'object' && !Array.isArray(snap.staleLabels)
            ? structuredClone(snap.staleLabels)
            : {};
    }

    clearHistoryStacks() {
        this.history = [];
        this.future = [];
        this.healthHistory = [];
        this.healthFuture = [];
    }

    pushHistory() {
        this.history.push(structuredClone(this.items));
        this.healthHistory = this.healthHistory || [];
        this.healthHistory.push(this.captureHealthSnapshot());
        if (this.history.length > 40) {
            this.history.shift();
            if (this.healthHistory.length > 40) {
                this.healthHistory.shift();
            }
        }
        this.future = [];
        this.healthFuture = [];
        this.dirty = true;
        this.mutationSeq++;
    }

    createNodeFromSourceItem(key, entityKey, item) {
        const candidate = {
            type: key,
            entityId: entityKey,
            label: item?.label,
            url: item?.url ?? '',
            route: item?.route || null,
            routeParams: item?.routeParams,
            icon: item?.icon || null,
            badge: item?.badge ?? null,
        };
        const [sanitized] = this.sanitizeImportedTree([candidate], 1, 1);
        if (sanitized) {
            return sanitized;
        }
        return this.createNode({
            type: key,
            entityId: entityKey !== null && entityKey !== undefined && entityKey !== '' ? String(entityKey).slice(0, 128) : null,
            label: this.t('type_custom', 'Yeni Bağlantı'),
            url: '',
        });
    }

    createNode({
        type = 'custom',
        entityId = null,
        label = '',
        url = '',
        route = null,
        routeParams = {},
        target = '_self',
        icon = null,
        badge = null,
        badgeColor = null,
        hideOnMobile = false,
        hideOnDesktop = false,
        syncLabel = false,
        syncBadge = false,
        dynamic = false,
        visibilityExpression = null,
    }) {
        return {
            id: this.generateId(),
            type,
            entityId,
            label,
            url,
            route,
            routeParams,
            target,
            icon,
            badge,
            badgeVariant: 'new',
            badgeColor,
            cssClass: '',
            visible: true,
            visibleFrom: null,
            visibleUntil: null,
            hideOnMobile,
            hideOnDesktop,
            syncLabel,
            syncBadge,
            dynamic,
            visibilityExpression,
            roles: [],
            attributes: {},
            extra: {},
            children: [],
        };
    }

    generateId() {
        if (typeof crypto !== 'undefined' && typeof crypto.randomUUID === 'function') {
            return 'item_' + crypto.randomUUID().replace(/-/g, '').slice(0, 12);
        }
        return 'item_' + Math.random().toString(36).slice(2, 10) + Date.now().toString(36).slice(-4);
    }

    reassignIds(node) {
        node.id = this.generateId();
        (node.children || []).forEach((c) => this.reassignIds(c));
    }

    countNodes(list) {
        return list.reduce((acc, item) => acc + 1 + this.countNodes(item.children || []), 0);
    }

    getSubtreeDepth(node) {
        if (!node || !Array.isArray(node.children) || !node.children.length) {
            return 1;
        }
        let maxChild = 0;
        for (let i = 0; i < node.children.length; i++) {
            const d = this.getSubtreeDepth(node.children[i]);
            if (d > maxChild) {
                maxChild = d;
            }
        }
        return 1 + maxChild;
    }

    getMaxListSubtreeDepth(list) {
        if (!Array.isArray(list) || !list.length) {
            return 0;
        }
        if (list === this.items && typeof this.treeIndex?.maxTreeDepth === 'number') {
            return this.treeIndex.maxTreeDepth;
        }
        let max = 0;
        for (let i = 0; i < list.length; i++) {
            const d = this.getSubtreeDepth(list[i]);
            if (d > max) {
                max = d;
            }
        }
        return max;
    }

    findNodeContext(id, list = this.items, parent = null, depth = 1) {
        for (let i = 0; i < list.length; i++) {
            if (list[i].id === id) {
                return { node: list[i], list, index: i, parent, depth };
            }
            const found = this.findNodeContext(id, list[i].children || [], list[i], depth + 1);
            if (found) {
                return found;
            }
        }
        return null;
    }

    isDescendant(potentialParentId, draggedNode) {
        if (!draggedNode) {
            return false;
        }
        if (draggedNode.id === potentialParentId) {
            return true;
        }
        if (
            this.treeIndex?.parentById?.has(potentialParentId)
            && this.treeIndex?.byId?.get(draggedNode.id) === draggedNode
        ) {
            let cur = this.treeIndex.parentById.get(potentialParentId);
            let hops = 0;
            while (cur && hops < 64) {
                if (cur.id === draggedNode.id) {
                    return true;
                }
                cur = this.treeIndex.parentById.get(cur.id);
                hops += 1;
            }
            return false;
        }
        return (draggedNode.children || []).some((c) => this.isDescendant(potentialParentId, c));
    }

    collectParentIds(list, set = new Set()) {
        list.forEach((item) => {
            if (item.children && item.children.length) {
                set.add(item.id);
                this.collectParentIds(item.children, set);
            }
        });
        return set;
    }

    moveGhost(x, y) {
        if (!this.dragState) {
            return;
        }
        const left = Math.max(8, Math.min(x + 14, window.innerWidth - 200)) - (this.dragState.ghostOriginX || 0);
        const top = Math.max(8, Math.min(y - 18, window.innerHeight - 48)) - (this.dragState.ghostOriginY || 0);
        this.dragState.ghost.style.transform = `translate3d(${left}px, ${top}px, 0)`;
    }

    clearDropClasses() {
        if (this.dragState?.hoveredCard) {
            this.dragState.hoveredCard.classList.remove('drop-before', 'drop-after', 'drop-inside', 'drop-forbidden');
            this.dragState.hoveredCard = null;
            return;
        }
        if (!this.hasTreeRootTarget) {
            return;
        }
        this.treeRootTarget.querySelectorAll('.drop-before, .drop-after, .drop-inside, .drop-forbidden').forEach((c) => {
            c.classList.remove('drop-before', 'drop-after', 'drop-inside', 'drop-forbidden');
        });
    }

    /* ---------------- Cut / Place & Searchable Move Modal ---------------- */
    startMoveMode(id) {
        const ctx = this.findNodeContext(id);
        if (!ctx) {
            return;
        }
        this.flushPendingSync();
        this.closeIconPickerState();
        this.customRolesModeForId = null;
        this.openEditorId = null;
        const nextMovingId = this.movingNodeId === id ? null : id;
        if (nextMovingId !== null && this.selectMode) {
            this.selectMode = false;
            this.selectedIds.clear();
            if (this.hasSelectModeBtnTarget) {
                this.selectModeBtnTarget.classList.remove('is-active');
                this.selectModeBtnTarget.setAttribute('aria-pressed', 'false');
            }
        }
        this.movingNodeId = nextMovingId;
        this.renderTree(false);
    }

    cancelMoveMode() {
        if (!this.movingNodeId) {
            return;
        }
        const prevId = this.movingNodeId;
        this.movingNodeId = null;
        this.renderTree(false);
        this.restoreTreeFocus(prevId);
    }

    renderMoveBanner(movingInfo) {
        if (!this.hasMoveBannerTarget) {
            return;
        }
        if (!movingInfo) {
            this.moveBannerTarget.hidden = true;
            this.moveBannerTarget.innerHTML = '';
            return;
        }

        const childCount = this.treeIndex
            ? Math.max(0, (this.treeIndex.countById.get(movingInfo.id) || 1) - 1)
            : this.countNodes(movingInfo.node.children || []);
        this.moveBannerTarget.hidden = false;
        this.moveBannerTarget.innerHTML = `
            <div class="lmb-move-banner-info">
                <span class="lmb-move-banner-tag">${this.svgIcon('scissors', 12)} ${this.escapeHtml(this.t('moving_item', 'Taşınıyor'))}</span>
                <strong>${this.escapeHtml(this.displayLabel(movingInfo.node))}</strong>
                ${childCount > 0 ? `<span class="lmb-badge-count">+${childCount} ${this.escapeHtml(this.t('sub_items', 'alt öğe'))}</span>` : ''}
            </div>
            <div class="lmb-toolbar-group">
                <button class="lmb-btn lmb-btn-sm" data-move-banner-action="root-top" type="button">${this.svgIcon('arrow-up-to-line', 13)} ${this.escapeHtml(this.t('move_root_top', 'En Üste'))}</button>
                <button class="lmb-btn lmb-btn-sm" data-move-banner-action="root-bottom" type="button">${this.svgIcon('arrow-down-to-line', 13)} ${this.escapeHtml(this.t('move_root_bottom', 'En Alta'))}</button>
                <button class="lmb-btn lmb-btn-sm lmb-btn-ghost" data-move-banner-action="cancel" type="button">${this.svgIcon('x', 13)} ${this.escapeHtml(this.t('cancel', 'İptal'))} (Esc)</button>
            </div>
        `;

        this.moveBannerTarget.querySelectorAll('[data-move-banner-action]').forEach((btn) => {
            btn.addEventListener('click', () => {
                const act = btn.dataset.moveBannerAction;
                if (act === 'cancel') {
                    this.cancelMoveMode();
                } else if (act === 'root-top') {
                    this.moveNodeToRootEdge(movingInfo.id, 'top');
                } else if (act === 'root-bottom') {
                    this.moveNodeToRootEdge(movingInfo.id, 'bottom');
                }
            });
        });
    }

    captureActiveTriggerEl() {
        if (typeof document === 'undefined' || typeof HTMLElement === 'undefined') {
            return null;
        }
        const active = document.activeElement;
        return active instanceof HTMLElement && active !== document.body && active !== document.documentElement && active.isConnected
            ? active
            : null;
    }

    openMoveModal(id) {
        if (!this.hasMoveModalTarget) {
            return;
        }
        const ctx = this.findNodeContext(id);
        if (!ctx) {
            return;
        }
        this.flushPendingSync();
        const active = this.captureActiveTriggerEl();
        this.closeMenuSwitcher();
        this.closeContextMenu();
        this.closeUtilityModal();
        this.lastModalTriggerEl = active;
        this.lastModalTriggerNodeId = id;
        const hadMoveMode = this.movingNodeId !== null;
        this.movingNodeId = null;
        this.moveModalNodeId = id;
        this.moveModalQuery = '';
        if (hadMoveMode) {
            this.renderTree(false);
        }
        this.renderMoveModal();
    }

    closeMoveModal() {
        const wasOpen = this.moveModalNodeId !== null;
        const restoreNodeId = this.lastModalTriggerNodeId;
        this.moveModalNodeId = null;
        this.moveModalQuery = '';
        if (this.hasMoveModalTarget) {
            this.moveModalTarget.onclick = null;
            this.moveModalTarget.onkeydown = null;
            this.moveModalTarget.hidden = true;
            this.moveModalTarget.innerHTML = '';
        }
        if (wasOpen) {
            if (this.lastModalTriggerEl && this.lastModalTriggerEl.isConnected) {
                this.lastModalTriggerEl.focus();
            } else if (restoreNodeId && this.hasTreeRootTarget) {
                this.treeRootTarget.querySelector(`[data-card-id="${this.escapeSelector(restoreNodeId)}"]`)?.focus();
            }
            this.lastModalTriggerEl = null;
            this.lastModalTriggerNodeId = null;
        }
    }

    renderMoveModal() {
        if (!this.hasMoveModalTarget || !this.moveModalNodeId) {
            return;
        }
        const ctx = this.findNodeContext(this.moveModalNodeId);
        if (!ctx) {
            this.closeMoveModal();
            return;
        }

        const indexedTotal = this.treeIndex?.countById?.get(ctx.node.id);
        const childCount = typeof indexedTotal === 'number'
            ? Math.max(0, indexedTotal - 1)
            : this.countNodes(ctx.node.children || []);
        this.moveModalTarget.hidden = false;
        this.moveModalTarget.innerHTML = `
            <div class="lmb-modal" role="dialog" aria-modal="true" aria-label="${this.escapeAttr(this.t('move_modal_title', 'Konuma Taşı'))}">
                <div class="lmb-modal-header">
                    <div class="lmb-card-title">
                        ${this.svgIcon('move', 15)}
                        <span>${this.escapeHtml(this.t('move_modal_title', 'Konuma Taşı'))}:</span>
                        <span>${this.escapeHtml(this.displayLabel(ctx.node))}</span>
                        ${childCount > 0 ? `<span class="lmb-badge-count">+${childCount}</span>` : ''}
                    </div>
                    <button class="lmb-btn lmb-btn-icon lmb-btn-ghost" type="button" data-modal-close aria-label="${this.escapeAttr(this.t('cancel', 'Kapat'))}">${this.svgIcon('x', 15)}</button>
                </div>
                <div class="lmb-modal-search">
                    <input class="lmb-input" type="search" aria-label="${this.escapeAttr(this.t('move_search_placeholder', 'Hedef öğe ara (isim veya yol)...'))}" data-move-modal-search placeholder="${this.escapeAttr(this.t('move_search_placeholder', 'Hedef öğe ara (isim veya yol)...'))}" value="${this.escapeAttr(this.moveModalQuery)}" />
                </div>
                <div class="lmb-move-target-list" data-move-target-list></div>
            </div>
        `;

        const modal = this.moveModalTarget;
        modal.onclick = (e) => {
            if (e.target === modal) {
                this.closeMoveModal();
            }
        };
        modal.onkeydown = (e) => this.handleModalTabTrap(e, modal);
        modal.querySelector('[data-modal-close]')?.addEventListener('click', () => this.closeMoveModal());

        const searchInput = modal.querySelector('[data-move-modal-search]');
        if (searchInput) {
            searchInput.addEventListener('input', () => {
                this.moveModalQuery = searchInput.value || '';
                this.renderMoveTargetList(ctx);
            });
            this.scheduleFocus(() => searchInput.focus());
        }

        this.renderMoveTargetList(ctx);
    }

    renderMoveTargetList(movingCtx) {
        if (!this.hasMoveModalTarget) {
            return;
        }
        const listEl = this.moveModalTarget.querySelector('[data-move-target-list]');
        if (!listEl) {
            return;
        }

        const movingSubtreeDepth = this.treeIndex?.subtreeDepthById?.get(movingCtx.node.id)
            || this.getSubtreeDepth(movingCtx.node);
        const allTargets = this.collectMoveTargets(this.items, movingCtx.node, movingSubtreeDepth);
        const q = this.moveModalQuery.trim().toLowerCase();
        const filtered = q === ''
            ? allTargets
            : allTargets.filter((t) => t.label.toLowerCase().includes(q) || t.trailText.toLowerCase().includes(q));

        const quickRootRows = q === '' ? `
            <div class="lmb-move-quick-row">
                <button class="lmb-btn lmb-btn-sm" type="button" data-modal-root="top">${this.svgIcon('arrow-up-to-line', 13)} ${this.escapeHtml(this.t('root_top_label', 'Kök Seviye — En Üst'))}</button>
                <button class="lmb-btn lmb-btn-sm" type="button" data-modal-root="bottom">${this.svgIcon('arrow-down-to-line', 13)} ${this.escapeHtml(this.t('root_bottom_label', 'Kök Seviye — En Alt'))}</button>
                ${movingCtx.parent ? `<button class="lmb-btn lmb-btn-sm" type="button" data-modal-lift-root>${this.svgIcon('outdent', 13)} ${this.escapeHtml(this.t('move_to_root', 'Köke Çıkar'))}</button>` : ''}
            </div>
        ` : '';

        const targetRows = filtered.length
            ? filtered.map((t) => `
                <div class="lmb-move-target-row">
                    <div class="lmb-move-target-meta">
                        ${t.trailText ? `<span class="lmb-move-breadcrumb">${this.escapeHtml(t.trailText)}</span>` : ''}
                        <span class="lmb-move-target-name">
                            <strong>${this.escapeHtml(t.label)}</strong>
                            <span class="lmb-badge-count">${this.escapeHtml(this.t('level', 'Seviye'))} ${t.depth}</span>
                        </span>
                    </div>
                    <div class="lmb-place-actions">
                        ${t.canSibling ? `<button class="lmb-btn lmb-btn-sm lmb-place-btn" type="button" data-modal-place="${this.escapeAttr(t.id)}" data-modal-pos="before">${this.svgIcon('arrow-up', 12)} ${this.escapeHtml(this.t('place_before', 'Üstüne'))}</button>` : ''}
                        ${t.canSibling ? `<button class="lmb-btn lmb-btn-sm lmb-place-btn" type="button" data-modal-place="${this.escapeAttr(t.id)}" data-modal-pos="after">${this.svgIcon('arrow-down', 12)} ${this.escapeHtml(this.t('place_after', 'Altına'))}</button>` : ''}
                        ${t.canInside ? `<button class="lmb-btn lmb-btn-sm lmb-place-btn lmb-place-btn-inside" type="button" data-modal-place="${this.escapeAttr(t.id)}" data-modal-pos="inside">${this.svgIcon('corner-down-right', 12)} ${this.escapeHtml(this.t('place_inside', 'İçine'))}</button>` : ''}
                    </div>
                </div>
            `).join('')
            : `<div class="lmb-loading-box">${this.escapeHtml(this.t('no_results', 'Sonuç bulunamadı'))}</div>`;

        listEl.innerHTML = quickRootRows + targetRows;

        listEl.onclick = (e) => {
            const rootBtn = e.target?.closest?.('[data-modal-root]');
            if (rootBtn && listEl.contains(rootBtn)) {
                const id = movingCtx.node.id;
                const edge = rootBtn.dataset.modalRoot;
                this.closeMoveModal();
                this.moveNodeToRootEdge(id, edge);
                return;
            }
            const liftBtn = e.target?.closest?.('[data-modal-lift-root]');
            if (liftBtn && listEl.contains(liftBtn)) {
                const id = movingCtx.node.id;
                this.closeMoveModal();
                this.moveNodeToRoot(id);
                return;
            }
            const placeBtn = e.target?.closest?.('[data-modal-place]');
            if (placeBtn && listEl.contains(placeBtn)) {
                const sourceId = movingCtx.node.id;
                const targetId = placeBtn.dataset.modalPlace;
                const pos = placeBtn.dataset.modalPos;
                this.closeMoveModal();
                this.moveNodeRelativeTo(sourceId, targetId, pos);
            }
        };
    }

    collectMoveTargets(list, movingNode, movingSubtreeDepth, trail = [], depth = 1, out = []) {
        list.forEach((item) => {
            if (item.id === movingNode.id) {
                return;
            }
            const label = this.displayLabel(item);
            const canSibling = (depth - 1 + movingSubtreeDepth) <= this.maxDepthValue;
            const canInside = item.type !== 'divider' && (depth + movingSubtreeDepth) <= this.maxDepthValue;
            if (canSibling || canInside) {
                out.push({
                    id: item.id,
                    label,
                    depth,
                    trailText: trail.join(' › '),
                    canSibling,
                    canInside,
                });
            }
            if (item.children && item.children.length) {
                this.collectMoveTargets(item.children, movingNode, movingSubtreeDepth, [...trail, label], depth + 1, out);
            }
        });
        return out;
    }

    /* ---------------- Unified Tree Move & Filter Helpers ---------------- */
    moveNodeRelativeTo(sourceId, targetId, position) {
        if (!sourceId || !targetId || sourceId === targetId || !['before', 'after', 'inside'].includes(position)) {
            return;
        }
        const srcCtx = this.findNodeContext(sourceId);
        const preTargetCtx = this.findNodeContext(targetId);
        if (!srcCtx || !preTargetCtx || this.isDescendant(targetId, srcCtx.node)) {
            return;
        }
        if (position === 'inside' && preTargetCtx.node.type === 'divider') {
            return;
        }
        const isNoOp = (position === 'before' && srcCtx.list === preTargetCtx.list && srcCtx.index === preTargetCtx.index - 1)
            || (position === 'after' && srcCtx.list === preTargetCtx.list && srcCtx.index === preTargetCtx.index + 1)
            || (position === 'inside' && srcCtx.parent?.id === preTargetCtx.node.id && srcCtx.index === srcCtx.list.length - 1);
        if (isNoOp) {
            if (this.movingNodeId !== null) {
                this.movingNodeId = null;
                this.renderTree(false);
                if (this.hasTreeRootTarget) {
                    this.treeRootTarget.querySelector(`[data-card-id="${this.escapeSelector(sourceId)}"]`)?.focus();
                }
            }
            return;
        }
        const subtreeDepth = this.getSubtreeDepth(srcCtx.node);
        const resultingDepth = (position === 'inside' ? preTargetCtx.depth : preTargetCtx.depth - 1) + subtreeDepth;
        if (resultingDepth > this.maxDepthValue) {
            this.showToast(this.t('max_depth_reached', 'Maksimum derinlik sınırı'));
            return;
        }

        this.pushHistory();
        const [moved] = srcCtx.list.splice(srcCtx.index, 1);
        const targetCtx = this.findNodeContext(targetId);
        if (!targetCtx) {
            this.items.push(moved);
        } else if (position === 'before') {
            targetCtx.list.splice(targetCtx.index, 0, moved);
        } else if (position === 'after') {
            targetCtx.list.splice(targetCtx.index + 1, 0, moved);
        } else if (position === 'inside') {
            targetCtx.node.children = targetCtx.node.children || [];
            targetCtx.node.children.push(moved);
            this.collapsedIds.delete(targetCtx.node.id);
        }

        this.movingNodeId = null;
        this.expandAncestorsOf(sourceId);
        this.renderTree();
        this.highlightMovedNode(sourceId);
        this.showToast(`"${this.displayLabel(moved)}" ${this.t('moved_toast', 'taşındı')}`);
    }

    moveNodeToRootEdge(id, edge) {
        const ctx = this.findNodeContext(id);
        if (!ctx) {
            return;
        }
        const isAlreadyAtEdge = !ctx.parent && (
            (edge === 'top' && ctx.index === 0)
            || (edge !== 'top' && ctx.index === this.items.length - 1)
        );
        if (isAlreadyAtEdge) {
            if (this.movingNodeId !== null) {
                this.movingNodeId = null;
                this.renderTree(false);
                if (this.hasTreeRootTarget) {
                    this.treeRootTarget.querySelector(`[data-card-id="${this.escapeSelector(id)}"]`)?.focus();
                }
            }
            return;
        }
        this.pushHistory();
        const [moved] = ctx.list.splice(ctx.index, 1);
        if (edge === 'top') {
            this.items.unshift(moved);
        } else {
            this.items.push(moved);
        }
        this.movingNodeId = null;
        this.renderTree();
        this.highlightMovedNode(id);
        this.showToast(`"${this.displayLabel(moved)}" ${this.t('moved_toast', 'taşındı')}`);
    }

    moveNodeToRoot(id) {
        const ctx = this.findNodeContext(id);
        if (!ctx || !ctx.parent) {
            return;
        }
        let topAncestor = ctx.parent;
        while (true) {
            const pCtx = this.findNodeContext(topAncestor.id);
            if (!pCtx || !pCtx.parent) {
                break;
            }
            topAncestor = pCtx.parent;
        }
        const topIndex = this.items.findIndex((it) => it.id === topAncestor.id);
        this.pushHistory();
        const [moved] = ctx.list.splice(ctx.index, 1);
        this.items.splice(topIndex >= 0 ? topIndex + 1 : this.items.length, 0, moved);
        this.movingNodeId = null;
        this.renderTree();
        this.highlightMovedNode(id);
        this.showToast(`"${this.displayLabel(moved)}" ${this.t('moved_toast', 'taşındı')}`);
    }

    moveSiblingEdge(id, edge) {
        if (this.lastFilterState !== null) {
            return;
        }
        const ctx = this.findNodeContext(id);
        if (!ctx || ctx.list.length < 2) {
            return;
        }
        const targetIndex = edge === 'top' ? 0 : ctx.list.length - 1;
        if (ctx.index === targetIndex) {
            return;
        }
        this.pushHistory();
        const [moved] = ctx.list.splice(ctx.index, 1);
        if (edge === 'top') {
            ctx.list.unshift(moved);
        } else {
            ctx.list.push(moved);
        }
        this.renderTree();
        this.highlightMovedNode(id);
    }

    expandAncestorsOf(id) {
        const ctx = this.findNodeContext(id);
        let parent = ctx?.parent || null;
        while (parent) {
            this.collapsedIds.delete(parent.id);
            parent = this.findNodeContext(parent.id)?.parent || null;
        }
    }

    highlightMovedNode(id) {
        if (!this.hasTreeRootTarget) {
            return;
        }
        const card = this.treeRootTarget.querySelector(`[data-card-id="${this.escapeSelector(id)}"]`);
        if (!card) {
            return;
        }
        const reducedMotion = typeof window !== 'undefined' && window.matchMedia?.('(prefers-reduced-motion: reduce)')?.matches;
        card.scrollIntoView({ behavior: reducedMotion ? 'auto' : 'smooth', block: 'nearest' });
        card.classList.add('is-just-moved');
        card.focus({ preventScroll: true });
        clearTimeout(this.highlightTimer);
        this.highlightTimer = setTimeout(() => {
            card.classList.remove('is-just-moved');
        }, 1200);
    }

    /* ---------------- Mobile Tabs, Bulk Actions, Drafts, Broken Links, Preview & History ---------------- */
    showMobileTree() {
        if (this.hasWorkspaceTarget) {
            this.workspaceTarget.dataset.lmbMobileTab = 'tree';
        }
        if (this.hasTabTreeBtnTarget) {
            this.tabTreeBtnTarget.classList.add('is-active');
            this.tabTreeBtnTarget.setAttribute('aria-selected', 'true');
        }
        if (this.hasTabSourcesBtnTarget) {
            this.tabSourcesBtnTarget.classList.remove('is-active');
            this.tabSourcesBtnTarget.setAttribute('aria-selected', 'false');
        }
    }

    showMobileSources() {
        if (this.hasWorkspaceTarget) {
            this.workspaceTarget.dataset.lmbMobileTab = 'sources';
        }
        if (this.hasTabTreeBtnTarget) {
            this.tabTreeBtnTarget.classList.remove('is-active');
            this.tabTreeBtnTarget.setAttribute('aria-selected', 'false');
        }
        if (this.hasTabSourcesBtnTarget) {
            this.tabSourcesBtnTarget.classList.add('is-active');
            this.tabSourcesBtnTarget.setAttribute('aria-selected', 'true');
        }
    }

    toggleSelectMode() {
        this.selectMode = !this.selectMode;
        if (this.selectMode) {
            this.movingNodeId = null;
        } else {
            this.selectedIds.clear();
        }
        if (this.hasSelectModeBtnTarget) {
            this.selectModeBtnTarget.classList.toggle('is-active', this.selectMode);
            this.selectModeBtnTarget.setAttribute('aria-pressed', this.selectMode ? 'true' : 'false');
        }
        this.renderTree(false);
    }

    renderBulkBar() {
        if (!this.hasBulkBarTarget) {
            return;
        }
        const byId = this.treeIndex?.byId || null;
        const visibleIds = this.lastFilterState ? this.lastFilterState.visibleIds : null;
        // Prune IDs no longer in tree or hidden by active search/filter.
        Array.from(this.selectedIds).forEach((id) => {
            const exists = byId ? byId.has(id) : (this.findNodeContext(id) !== null);
            if (!exists || (visibleIds && !visibleIds.has(id))) {
                this.selectedIds.delete(id);
            }
        });

        const count = this.selectedIds.size;
        if (!this.selectMode || count === 0) {
            this.bulkBarTarget.hidden = true;
            this.bulkBarTarget.innerHTML = '';
            return;
        }

        this.bulkBarTarget.hidden = false;
        this.bulkBarTarget.innerHTML = `
            <span class="lmb-bulk-count"><strong>${count}</strong> ${this.escapeHtml(this.t('selected_count', 'seçildi'))}</span>
            <div class="lmb-toolbar-group">
                <button class="lmb-btn lmb-btn-sm" type="button" data-bulk-op="top">${this.svgIcon('arrow-up-to-line', 13)} ${this.escapeHtml(this.t('move_root_top', 'En Üste'))}</button>
                <button class="lmb-btn lmb-btn-sm" type="button" data-bulk-op="bottom">${this.svgIcon('arrow-down-to-line', 13)} ${this.escapeHtml(this.t('move_root_bottom', 'En Alta'))}</button>
                <button class="lmb-btn lmb-btn-sm" type="button" data-bulk-op="show">${this.escapeHtml(this.t('show_items', 'Göster'))}</button>
                <button class="lmb-btn lmb-btn-sm" type="button" data-bulk-op="hide">${this.escapeHtml(this.t('hide_items', 'Gizle'))}</button>
                <button class="lmb-btn lmb-btn-sm lmb-btn-danger-ghost" type="button" data-bulk-op="delete">${this.svgIcon('trash', 13)} ${this.escapeHtml(this.t('delete_items', 'Sil'))}</button>
                <button class="lmb-btn lmb-btn-sm lmb-btn-ghost" type="button" data-bulk-op="clear" aria-label="${this.escapeAttr(this.t('cancel', 'Seçimi temizle'))}" title="${this.escapeAttr(this.t('cancel', 'Seçimi temizle'))}">${this.svgIcon('x', 13)}</button>
            </div>
        `;

        this.bulkBarTarget.querySelectorAll('[data-bulk-op]').forEach((btn) => {
            btn.addEventListener('click', () => this.applyBulkAction(btn.dataset.bulkOp));
        });
    }

    applyBulkAction(op) {
        const ids = Array.from(this.selectedIds);
        if (!ids.length) {
            return;
        }
        if (op === 'clear') {
            this.selectedIds.clear();
            this.renderTree(false);
            return;
        }
        const index = this.treeIndex || this.buildTreeIndex(this.items);
        const visibleIds = this.lastFilterState ? this.lastFilterState.visibleIds : null;
        const validIds = ids.filter((id) => index.byId.has(id) && (!visibleIds || visibleIds.has(id)));
        if (!validIds.length) {
            this.selectedIds.clear();
            this.renderTree(false);
            return;
        }
        if (op === 'show' || op === 'hide') {
            const targetVisible = op === 'show';
            const hasChange = validIds.some((id) => {
                const node = index.byId.get(id);
                return node && Boolean(node.visible) !== targetVisible;
            });
            if (!hasChange) {
                return;
            }
            this.pushHistory();
            validIds.forEach((id) => {
                const node = index.byId.get(id);
                if (node) {
                    node.visible = targetVisible;
                }
            });
        } else if (op === 'delete') {
            this.pushHistory();
            const deleteSet = new Set(validIds);
            this.items = this.removeNodesByIds(this.items, deleteSet);
            this.selectedIds.clear();
            if (this.openEditorId && !this.findNodeContext(this.openEditorId)) {
                this.openEditorId = null;
                this.customRolesModeForId = null;
                this.closeIconPickerState();
            }
        } else if (op === 'top' || op === 'bottom') {
            const topMostSet = new Set(validIds.filter((id) => {
                let p = index.parentById.get(id) || null;
                while (p) {
                    if (this.selectedIds.has(p.id)) {
                        return false;
                    }
                    p = index.parentById.get(p.id) || null;
                }
                return true;
            }));
            // Check whether every top-most selected node is already positioned at the target root edge.
            const topMostCount = topMostSet.size;
            const alreadyAtEdge = topMostCount > 0 && topMostCount <= this.items.length
                && (op === 'top'
                    ? this.items.slice(0, topMostCount).every((n) => topMostSet.has(n.id))
                    : this.items.slice(this.items.length - topMostCount).every((n) => topMostSet.has(n.id)));
            if (alreadyAtEdge) {
                return;
            }
            this.pushHistory();
            // Extract top-most selected nodes in document order (single pass).
            const extracted = [];
            const extractPass = (list) => {
                const kept = [];
                list.forEach((node) => {
                    if (topMostSet.has(node.id)) {
                        extracted.push(node);
                        return;
                    }
                    if (Array.isArray(node.children) && node.children.length) {
                        node.children = extractPass(node.children);
                    }
                    kept.push(node);
                });
                return kept;
            };
            this.items = extractPass(this.items);
            if (op === 'top') {
                this.items.unshift(...extracted);
            } else {
                this.items.push(...extracted);
            }
        }
        this.renderTree();
        if (op === 'delete') {
            this.restoreTreeFocus();
        }
    }

    renderBrokenBanner() {
        if (!this.hasBrokenBannerTarget) {
            return;
        }
        const byId = this.treeIndex?.byId || null;
        const activeBroken = Array.from(this.brokenIds).filter((id) => (byId ? byId.has(id) : this.findNodeContext(id) !== null));
        if (activeBroken.length === 0) {
            this.brokenBannerTarget.hidden = true;
            this.brokenBannerTarget.innerHTML = '';
            return;
        }
        this.brokenBannerTarget.hidden = false;
        this.brokenBannerTarget.innerHTML = `
            <span class="lmb-notice-text">${this.svgIcon('alert-triangle', 14)} <strong>${activeBroken.length}</strong> ${this.escapeHtml(this.t('broken_notice', 'kırık / silinmiş kaynak bağlantısı bulundu'))}</span>
            <button class="lmb-btn lmb-btn-sm" type="button" data-clean-broken>${this.svgIcon('trash', 13)} ${this.escapeHtml(this.t('clean_broken', 'Kırıkları Temizle'))}</button>
        `;
        this.brokenBannerTarget.querySelector('[data-clean-broken]')?.addEventListener('click', () => this.cleanBrokenItems());
    }

    cleanBrokenItems() {
        const byId = this.treeIndex?.byId || null;
        const ids = Array.from(this.brokenIds).filter((id) => (byId ? byId.has(id) : this.findNodeContext(id) !== null));
        if (!ids.length) {
            this.renderTree(false);
            return;
        }
        this.pushHistory();
        const idSet = new Set(ids);
        let removed = 0;
        const countBrokenInSubtree = (node) => {
            if (!node) {
                return;
            }
            if (idSet.has(node.id)) {
                removed++;
            }
            if (Array.isArray(node.children)) {
                node.children.forEach(countBrokenInSubtree);
            }
        };
        this.items = this.removeNodesByIds(this.items, idSet, (removedNode) => {
            countBrokenInSubtree(removedNode);
        });
        if (this.openEditorId && !this.findNodeContext(this.openEditorId)) {
            this.openEditorId = null;
            this.customRolesModeForId = null;
            this.closeIconPickerState();
        }
        this.renderTree();
        this.restoreTreeFocus();
        this.showToast(`${removed} ${this.t('broken_cleaned', 'kırık öğe temizlendi')}`);
    }

    renderServerDraftBanner() {
        if (!this.hasServerDraftBannerTarget) {
            return;
        }
        if (!this.hasDraftValue) {
            this.serverDraftBannerTarget.hidden = true;
            this.serverDraftBannerTarget.innerHTML = '';
            return;
        }
        this.serverDraftBannerTarget.hidden = false;
        this.serverDraftBannerTarget.innerHTML = `
            <span class="lmb-notice-text">${this.svgIcon('sparkles', 14)} ${this.escapeHtml(this.t('server_draft_notice', 'Bu menüde yayınlanmamış sunucu taslağı var'))}</span>
            <div class="lmb-toolbar-group">
                <button class="lmb-btn lmb-btn-sm lmb-btn-primary" type="button" data-publish-server-draft>${this.escapeHtml(this.t('publish', 'Yayınla'))}</button>
                <button class="lmb-btn lmb-btn-sm lmb-btn-ghost" type="button" data-discard-server-draft>${this.escapeHtml(this.t('discard_server_draft', 'Taslağı İptal Et'))}</button>
            </div>
        `;
        this.serverDraftBannerTarget.querySelector('[data-publish-server-draft]')?.addEventListener('click', () => this.save(false, false));
        this.serverDraftBannerTarget.querySelector('[data-discard-server-draft]')?.addEventListener('click', () => this.discardServerDraft());
    }

    renderStaleBanner() {
        if (!this.hasStaleBannerTarget) {
            return;
        }
        const byId = this.treeIndex?.byId || null;
        const entries = Object.entries(this.staleLabels || {}).filter(([id, info]) => {
            const node = byId ? byId.get(id) : this.findNodeContext(id)?.node;
            return node && info && typeof info.fresh === 'string' && info.fresh !== '' && node.label !== info.fresh;
        });
        if (!entries.length) {
            this.staleBannerTarget.hidden = true;
            this.staleBannerTarget.innerHTML = '';
            return;
        }
        this.staleBannerTarget.hidden = false;
        this.staleBannerTarget.innerHTML = `
            <span class="lmb-notice-text">${this.svgIcon('refresh-cw', 14)} <strong>${entries.length}</strong> ${this.escapeHtml(this.t('stale_labels_notice', 'öğenin başlığı veritabanında güncellenmiş'))}</span>
            <button class="lmb-btn lmb-btn-sm lmb-btn-primary" type="button" data-sync-stale-labels>${this.svgIcon('refresh-cw', 12)} ${this.escapeHtml(this.t('sync_labels_btn', 'İsimleri Eşitle'))}</button>
        `;
        this.staleBannerTarget.querySelector('[data-sync-stale-labels]')?.addEventListener('click', () => this.syncStaleLabels());
    }

    syncStaleLabels() {
        const byId = this.treeIndex?.byId || null;
        const pending = Object.entries(this.staleLabels || {}).filter(([id, info]) => {
            const node = byId ? byId.get(id) : this.findNodeContext(id)?.node;
            return node && info && typeof info.fresh === 'string' && info.fresh !== '' && node.label !== info.fresh;
        });
        if (!pending.length) {
            this.renderTree(false);
            return;
        }
        this.pushHistory();
        const postHistoryIndex = this.buildTreeIndex(this.items);
        let synced = 0;
        pending.forEach(([id, info]) => {
            const node = postHistoryIndex.byId.get(id);
            if (node && info && typeof info.fresh === 'string' && info.fresh !== '' && node.label !== info.fresh) {
                node.label = info.fresh;
                synced++;
            }
        });
        this.renderTree();
        this.showToast(`${synced} ${this.t('labels_synced_toast', 'öğe başlığı eşitlendi')}`);
    }

    getDuplicateKey(item) {
        if (!item || item.type === 'divider' || item.type === 'heading') {
            return null;
        }
        if (item.entityId !== null && item.entityId !== undefined && item.entityId !== '') {
            return `entity:${item.type}:${item.entityId}`;
        }
        const rawUrl = String(item.url ?? '').trim().toLowerCase();
        const url = rawUrl.replace(/\/+$/, '') || (rawUrl.startsWith('/') ? '/' : '');
        if (url && url !== '#') {
            return `url:${url}`;
        }
        return null;
    }

    computeTreeDiagnostics(list) {
        const duplicateKeys = new Map();
        const statusCounts = { hidden: 0, scheduled: 0, broken: 0, duplicate: 0, dynamic: 0 };
        const walk = (nodes) => {
            if (!Array.isArray(nodes)) {
                return;
            }
            nodes.forEach((n) => {
                if (!n || typeof n !== 'object') {
                    return;
                }
                if (!n.visible) statusCounts.hidden++;
                if (n.visibleFrom || n.visibleUntil) statusCounts.scheduled++;
                if (this.brokenIds?.has?.(n.id)) statusCounts.broken++;
                if (n.dynamic) statusCounts.dynamic++;
                const key = this.getDuplicateKey(n);
                if (key) {
                    const next = (duplicateKeys.get(key) || 0) + 1;
                    duplicateKeys.set(key, next);
                    if (next === 2) {
                        statusCounts.duplicate += 2;
                    } else if (next > 2) {
                        statusCounts.duplicate += 1;
                    }
                }
                if (Array.isArray(n.children) && n.children.length) {
                    walk(n.children);
                }
            });
        };
        walk(list || []);
        return { duplicateKeys, statusCounts };
    }

    computeDuplicateKeys(list) {
        return this.computeTreeDiagnostics(list).duplicateKeys;
    }

    useServerIconPicker() {
        return Boolean(this.uxIconsEnabledValue && this.iconifyEnabledValue && this.iconsUrlValue);
    }

    canLockIconName(name) {
        return Boolean(
            this.iconLockAllowedValue
            && this.iconLockUrlValue
            && /^[a-z0-9-]+:[a-z0-9-]+$/i.test(String(name || '').trim())
        );
    }

    renderIconLockStatusHTML(rawIcon) {
        const name = String(rawIcon || '').trim();
        if (!this.canLockIconName(name)) {
            return '';
        }
        if (this.lockedIcons.has(name)) {
            return `<span class="lmb-icon-locked-pill" title="${this.escapeAttr(this.t('icon_locked_badge', 'Kilitli'))}">${this.svgIcon('lock', 11)} ${this.escapeHtml(this.t('icon_locked_badge', 'Kilitli'))}</span>`;
        }
        const isLocking = Boolean(this.inFlightIconLocks?.has(name));
        return `<button class="lmb-btn lmb-btn-sm" type="button" data-lock-current-icon="${this.escapeAttr(name)}" ${isLocking ? 'disabled' : ''} title="${this.escapeAttr(this.t('icon_lock_option', 'Seçilen ikonu projeye import et (kilitle)'))}">${this.svgIcon('lock', 12)} ${this.escapeHtml(this.t('icon_lock_btn', 'Kilitle'))}</button>`;
    }

    updateIconLockSlot(editor, rawIcon) {
        if (!editor || !editor.isConnected) {
            return;
        }
        const slot = editor.querySelector('[data-icon-lock-slot]');
        if (!slot) {
            return;
        }
        slot.innerHTML = this.renderIconLockStatusHTML(rawIcon);
        this.bindLockIconButton(editor);
    }

    bindLockIconButton(editor) {
        const btn = editor?.querySelector('[data-lock-current-icon]');
        if (!btn) {
            return;
        }
        btn.addEventListener('click', async (e) => {
            e.stopPropagation();
            const iconName = btn.dataset.lockCurrentIcon;
            if (!iconName) {
                return;
            }
            btn.disabled = true;
            await this.lockServerIcon(iconName);
            if (editor.isConnected) {
                const iconInput = editor.querySelector('[data-field="icon"]');
                const currentName = iconInput ? iconInput.value : iconName;
                this.updateIconLockSlot(editor, currentName);
            }
        });
    }

    getIconNames() {
        const builtIn = Object.keys(ICON_PATHS);
        const custom = (this.iconsValue || []).map((i) => String(i || '').trim()).filter(Boolean);
        return [...new Set([...custom, ...builtIn.map((name) => `lucide:${name}`)])];
    }

    renderIconPreview(rawIcon, size = 14) {
        const trimmed = String(rawIcon || '').trim();
        if (!trimmed) {
            return '';
        }
        if (this.svgCache.has(trimmed)) {
            return this.svgCache.get(trimmed);
        }
        const shortName = trimmed.startsWith('lucide:') ? trimmed.slice(7) : trimmed;
        if (Object.hasOwn(ICON_PATHS, shortName)) {
            return this.svgIcon(shortName, size);
        }
        return `<span class="lmb-icon-fallback">${this.escapeHtml(shortName.slice(0, 2).toUpperCase())}</span>`;
    }

    scheduleIconLivePreview(rawIcon, previewEl, cardIconSlot = null, inputEl = null) {
        clearTimeout(this.iconPreviewTimer);
        if (this.iconPreviewAbortController) {
            this.iconPreviewAbortController.abort();
            this.iconPreviewAbortController = null;
        }
        if (!this.uxIconsEnabledValue || !this.iconPreviewUrlValue || !previewEl) {
            return;
        }
        const name = String(rawIcon || '').trim();
        if (!name || name.length > 100 || name.includes('..') || this.svgCache.has(name) || !/^[a-z0-9][a-z0-9_-]*(?::[a-z0-9][a-z0-9_-]*)*$/i.test(name)) {
            return;
        }
        this.iconPreviewTimer = setTimeout(async () => {
            const ctrl = new AbortController();
            this.iconPreviewAbortController = ctrl;
            const svg = await this.warmServerIcon(name, ctrl.signal);
            if (this.iconPreviewAbortController === ctrl) {
                this.iconPreviewAbortController = null;
            }
            if (!this.element.isConnected || !previewEl.isConnected) {
                return;
            }
            if (inputEl && inputEl.value.trim() !== name) {
                return;
            }
            if (svg) {
                previewEl.innerHTML = svg;
                if (cardIconSlot && cardIconSlot.isConnected) {
                    cardIconSlot.innerHTML = svg;
                    cardIconSlot.hidden = false;
                }
            }
            const editor = previewEl.closest('.lmb-node-editor');
            if (editor) {
                this.updateIconLockSlot(editor, name);
            }
        }, 380);
    }

    async warmServerIcon(name, signal = undefined) {
        if (!this.iconPreviewUrlValue || !name) {
            return '';
        }
        try {
            const sep = this.iconPreviewUrlValue.includes('?') ? '&' : '?';
            const safePreviewUrl = this.resolveSameOriginApiUrl(`${this.iconPreviewUrlValue}${sep}name=${encodeURIComponent(name)}`);
            if (!safePreviewUrl) {
                return '';
            }
            const response = await fetch(safePreviewUrl, {
                headers: { Accept: 'application/json', 'X-Requested-With': 'XMLHttpRequest' },
                signal,
            });
            if (!response.ok) {
                return '';
            }
            const data = await response.json();
            if (data.locked) {
                this.lockedIcons.add(name);
            }
            if (typeof data.svg === 'string' && data.svg !== '') {
                return this.cacheSvg(name, data.svg);
            }
        } catch {
            // Silent preview fallback (includes AbortError).
        }
        return '';
    }

    async lockServerIcon(name) {
        if (!this.canLockIconName(name) || this.inFlightIconLocks.has(name)) {
            return false;
        }
        this.inFlightIconLocks.add(name);
        const ctrl = this.trackAbortController();
        const safeLockUrl = this.resolveSameOriginApiUrl(this.iconLockUrlValue);
        try {
            if (!safeLockUrl) {
                throw new Error(this.t('unsafe_url', 'Geçersiz URL protokolü'));
            }
            const response = await fetch(safeLockUrl, {
                method: 'POST',
                headers: {
                    'Content-Type': 'application/json',
                    Accept: 'application/json',
                    'X-Requested-With': 'XMLHttpRequest',
                    'X-CSRF-TOKEN': this.csrfTokenValue,
                },
                body: JSON.stringify({ name }),
                signal: ctrl.signal,
            });
            const data = await response.json().catch(() => ({}));
            if (!this.element.isConnected) {
                return false;
            }
            if (!response.ok || !data.locked) {
                throw new Error(data.error || this.t('icon_lock_error', 'İkon import edilemedi'));
            }
            this.lockedIcons.add(name);
            let cachedSvg = '';
            if (typeof data.svg === 'string' && data.svg !== '') {
                cachedSvg = this.cacheSvg(name, data.svg);
            }
            if (cachedSvg && this.hasTreeRootTarget) {
                const editor = this.treeRootTarget.querySelector('.lmb-node-editor');
                if (editor) {
                    const iconInput = editor.querySelector('[data-field="icon"]');
                    if (iconInput && iconInput.value.trim() === name) {
                        const livePreview = editor.querySelector('[data-icon-live-preview]');
                        if (livePreview) {
                            livePreview.innerHTML = cachedSvg;
                        }
                        const card = editor.closest('.lmb-node-card');
                        const cardIconSlot = card?.querySelector('[data-card-icon-slot]');
                        if (cardIconSlot) {
                            cardIconSlot.innerHTML = cachedSvg;
                            cardIconSlot.hidden = false;
                        }
                    }
                }
            }
            if (!data.alreadyLocked) {
                this.showToast(`"${name}" ${this.t('icon_locked_toast', 'projeye import edildi')}`);
            }
            return true;
        } catch (err) {
            if (err?.name !== 'AbortError' && this.element.isConnected) {
                this.showToast(err.message || this.t('icon_lock_error', 'İkon import edilemedi'));
            }
            return false;
        } finally {
            this.inFlightIconLocks.delete(name);
            this.releaseAbortController(ctrl);
            if (this.element.isConnected && this.hasTreeRootTarget) {
                const editor = this.treeRootTarget.querySelector('.lmb-node-editor');
                const iconInput = editor?.querySelector('[data-field="icon"]');
                if (editor && iconInput && iconInput.value.trim() === name) {
                    this.updateIconLockSlot(editor, iconInput.value);
                }
            }
        }
    }

    async fetchIcons() {
        if (!this.useServerIconPicker()) {
            return;
        }
        clearTimeout(this.iconSearchTimer);
        this.iconSearchTimer = null;
        const st = this.iconPickerState;
        const q = (this.iconPickerQuery || '').trim();

        if (this.iconAbortController) {
            this.iconAbortController.abort();
            this.iconAbortController = null;
        }

        if (q.length < 2) {
            st.loading = false;
            st.error = false;
            st.items = [];
            this.updateIconPickerBodyDOM();
            return;
        }

        const ctrl = new AbortController();
        this.iconAbortController = ctrl;

        st.loading = true;
        st.error = false;
        this.updateIconPickerBodyDOM();

        const sep = this.iconsUrlValue.includes('?') ? '&' : '?';
        const params = new URLSearchParams({
            q,
            limit: '36',
        });
        if (st.prefix) {
            params.set('prefix', st.prefix);
        }

        const safeIconsUrl = this.resolveSameOriginApiUrl(`${this.iconsUrlValue}${sep}${params.toString()}`);

        try {
            if (!safeIconsUrl) {
                throw new Error('Blocked unsafe API URL');
            }
            const response = await fetch(safeIconsUrl, {
                headers: { Accept: 'application/json', 'X-Requested-With': 'XMLHttpRequest' },
                signal: ctrl.signal,
            });
            if (!response.ok) {
                throw new Error('HTTP ' + response.status);
            }
            const data = await response.json();
            if (!this.element.isConnected || this.iconAbortController !== ctrl) {
                return;
            }
            const fetched = (Array.isArray(data.items) ? data.items : []).map((it) => {
                if (!it || typeof it.name !== 'string') {
                    return null;
                }
                const cleanSvg = typeof it.svg === 'string' && it.svg !== '' ? this.cacheSvg(it.name, it.svg) : '';
                if (it.locked) {
                    this.lockedIcons.add(it.name);
                }
                return {
                    name: it.name,
                    svg: cleanSvg,
                    locked: Boolean(it.locked),
                };
            }).filter(Boolean);
            st.loading = false;
            st.error = false;
            st.items = fetched;
            this.updateIconPickerBodyDOM();
        } catch (err) {
            if (err?.name === 'AbortError' || !this.element.isConnected || this.iconAbortController !== ctrl) {
                return;
            }
            st.loading = false;
            st.error = true;
            st.items = [];
            this.updateIconPickerBodyDOM();
        } finally {
            if (this.iconAbortController === ctrl) {
                this.iconAbortController = null;
            }
        }
    }

    updateIconPickerBodyDOM() {
        if (!this.hasTreeRootTarget) {
            return;
        }
        const editor = this.treeRootTarget.querySelector('.lmb-node-editor');
        if (!editor) {
            return;
        }
        const id = editor.dataset.editorFor;
        const ctx = this.findNodeContext(id);
        if (!ctx) {
            return;
        }
        const popover = editor.querySelector('[data-icon-picker-popover]');
        if (!popover) {
            return;
        }
        const prefixEl = popover.querySelector('[data-icon-prefix-bar]');
        if (prefixEl) {
            const activePrefixBtn = typeof document !== 'undefined' && document.activeElement instanceof HTMLElement && prefixEl.contains(document.activeElement)
                ? document.activeElement.closest('[data-icon-prefix]')
                : null;
            const focusedPrefix = activePrefixBtn?.dataset?.iconPrefix ?? null;
            prefixEl.innerHTML = this.renderIconPrefixBarInnerHTML();
            if (focusedPrefix !== null) {
                prefixEl.querySelector(`[data-icon-prefix="${this.escapeSelector(focusedPrefix)}"]`)?.focus();
            }
        }
        const gridEl = popover.querySelector('[data-icon-picker-grid]');
        if (gridEl) {
            gridEl.innerHTML = this.renderIconPickerGridHTML(ctx.node.icon || '');
        }
        this.bindIconPickerControls(editor);
        this.bindIconPickerGridClicks(editor, ctx);
    }

    renderIconPrefixBarInnerHTML() {
        const st = this.iconPickerState;
        const sets = this.iconifyPrefixesValue || [];
        if (!sets.length) {
            return '';
        }
        return `
            <button class="lmb-icon-prefix-chip ${st.prefix === '' ? 'is-active' : ''}" type="button" data-icon-prefix="" aria-pressed="${st.prefix === '' ? 'true' : 'false'}">${this.escapeHtml(this.t('icon_all_sets', 'Tümü'))}</button>
            ${sets.map((set) => `
                <button class="lmb-icon-prefix-chip ${st.prefix === set ? 'is-active' : ''}" type="button" data-icon-prefix="${this.escapeAttr(set)}" aria-pressed="${st.prefix === set ? 'true' : 'false'}">${this.escapeHtml(set)}</button>
            `).join('')}
        `;
    }

    renderIconPickerPopoverHTML(currentIcon) {
        const serverMode = this.useServerIconPicker();
        return `
            <div class="lmb-icon-picker-popover" data-icon-picker-popover>
                ${serverMode && this.iconLockAllowedValue && this.iconLockUrlValue ? `
                    <div class="lmb-icon-lock-bar">
                        <label class="lmb-toggle lmb-icon-lock-opt">
                            <input type="checkbox" data-icon-auto-lock ${this.iconAutoLock ? 'checked' : ''} />
                            ${this.svgIcon('lock', 12)} ${this.escapeHtml(this.t('icon_lock_option', 'Seçilen ikonu projeye import et (kilitle)'))}
                        </label>
                    </div>
                ` : ''}
                <div class="lmb-icon-picker-head">
                    <input class="lmb-input" type="search" data-icon-search aria-label="${this.escapeAttr(this.t('icon_search_placeholder', 'İkon ara...'))}" placeholder="${this.escapeAttr(this.t('icon_search_placeholder', 'İkon ara...'))}" value="${this.escapeAttr(this.iconPickerQuery)}" />
                    ${currentIcon ? `<button class="lmb-btn lmb-btn-sm lmb-btn-ghost" type="button" data-clear-icon>${this.escapeHtml(this.t('clear_icon', 'Temizle'))}</button>` : ''}
                </div>
                ${serverMode ? `<div class="lmb-icon-prefix-bar" data-icon-prefix-bar>${this.renderIconPrefixBarInnerHTML()}</div>` : ''}
                <div class="lmb-icon-picker-grid" data-icon-picker-grid>
                    ${this.renderIconPickerGridHTML(currentIcon)}
                </div>
            </div>
        `;
    }

    renderIconPickerGridHTML(currentIcon) {
        if (this.useServerIconPicker()) {
            const st = this.iconPickerState;
            const q = (this.iconPickerQuery || '').trim();
            if (st.loading) {
                return `<div class="lmb-loading-box" style="grid-column:1 / -1;">${this.escapeHtml(this.t('loading', 'Yükleniyor...'))}</div>`;
            }
            if (st.error) {
                return `<div class="lmb-loading-box" style="grid-column:1 / -1;">${this.escapeHtml(this.t('load_error', 'Yükleme başarısız oldu'))}</div>`;
            }
            if (q.length < 2) {
                const suggestions = ['home', 'shopping', 'tag', 'phone', 'mail', 'star', 'truck', 'gift', 'user', 'settings', 'heart', 'layers'];
                return `
                    <div class="lmb-loading-box" style="grid-column:1 / -1;">
                        <div>${this.escapeHtml(this.t('icon_iconify_hint', 'Iconify kütüphanesinde aramak için en az 2 harf yazın'))}</div>
                        <div class="lmb-icon-suggestions">
                            ${suggestions.map((word) => `<button class="lmb-icon-prefix-chip" type="button" data-icon-suggest="${this.escapeAttr(word)}">${this.escapeHtml(word)}</button>`).join('')}
                        </div>
                    </div>
                `;
            }
            if (!st.items.length) {
                return `<div class="lmb-loading-box" style="grid-column:1 / -1;">${this.escapeHtml(this.t('no_results', 'Sonuç bulunamadı'))}</div>`;
            }
            return st.items.map((it) => {
                const iconName = it.name;
                const shortLabel = iconName.includes(':') ? iconName.split(':').slice(1).join(':') : iconName;
                const active = currentIcon === iconName;
                const isLocked = Boolean(it.locked || this.lockedIcons.has(iconName));
                const svgMarkup = it.svg || this.renderIconPreview(iconName, 18);
                return `
                    <button class="lmb-icon-picker-btn ${active ? 'is-selected' : ''}" type="button" data-pick-icon="${this.escapeAttr(iconName)}" aria-pressed="${active ? 'true' : 'false'}" title="${this.escapeAttr(iconName)}">
                        ${isLocked ? `<span class="lmb-icon-tile-lock" title="${this.escapeAttr(this.t('icon_locked_badge', 'Kilitli'))}">${this.svgIcon('lock', 10)}</span>` : ''}
                        ${svgMarkup}
                        <span>${this.escapeHtml(shortLabel)}</span>
                    </button>
                `;
            }).join('');
        }

        const q = (this.iconPickerQuery || '').trim().toLowerCase();
        const names = this.getIconNames().filter((n) => q === '' || n.toLowerCase().includes(q));
        if (!names.length) {
            return `<div class="lmb-loading-box" style="grid-column:1 / -1;">${this.escapeHtml(this.t('no_results', 'Sonuç bulunamadı'))}</div>`;
        }
        return names.map((iconName) => {
            const shortLabel = iconName.startsWith('lucide:') ? iconName.slice(7) : iconName;
            const active = currentIcon === iconName || currentIcon === shortLabel;
            return `
                <button class="lmb-icon-picker-btn ${active ? 'is-selected' : ''}" type="button" data-pick-icon="${this.escapeAttr(iconName)}" aria-pressed="${active ? 'true' : 'false'}" title="${this.escapeAttr(iconName)}">
                    ${this.renderIconPreview(iconName, 16)}
                    <span>${this.escapeHtml(shortLabel)}</span>
                </button>
            `;
        }).join('');
    }

    bindIconPickerControls(editor) {
        const autoLockCb = editor.querySelector('[data-icon-auto-lock]');
        if (autoLockCb && !autoLockCb.dataset.bound) {
            autoLockCb.dataset.bound = '1';
            autoLockCb.addEventListener('change', () => {
                this.iconAutoLock = autoLockCb.checked;
            });
        }

        editor.querySelectorAll('[data-icon-prefix]').forEach((btn) => {
            btn.addEventListener('click', (e) => {
                e.stopPropagation();
                const prefix = btn.dataset.iconPrefix || '';
                this.iconPickerState.prefix = prefix;
                if ((this.iconPickerQuery || '').trim().length >= 2) {
                    this.fetchIcons();
                } else {
                    this.updateIconPickerBodyDOM();
                }
                this.scheduleFocus(() => {
                    if (this.hasTreeRootTarget) {
                        this.treeRootTarget.querySelector(`[data-icon-prefix="${this.escapeSelector(prefix)}"]`)?.focus();
                    }
                });
            });
        });

        editor.querySelectorAll('[data-icon-suggest]').forEach((btn) => {
            btn.addEventListener('click', (e) => {
                e.stopPropagation();
                const word = btn.dataset.iconSuggest || '';
                this.iconPickerQuery = word;
                const input = editor.querySelector('[data-icon-search]');
                if (input) {
                    input.value = word;
                    input.focus();
                }
                this.fetchIcons();
            });
        });
    }

    bindIconPickerGridClicks(editor, ctx) {
        editor.querySelectorAll('[data-pick-icon]').forEach((btn) => {
            btn.addEventListener('click', async (e) => {
                e.stopPropagation();
                const picked = btn.dataset.pickIcon;
                const freshCtx = this.findNodeContext(ctx.node.id);
                if (!picked || !freshCtx) {
                    return;
                }
                this.pushHistory();
                freshCtx.node.icon = picked;
                this.closeIconPickerState();
                this.renderTree();
                this.restoreTreeFocus(freshCtx.node.id, `[data-editor-for="${this.escapeSelector(freshCtx.node.id)}"] [data-toggle-icon-picker]`);
                if (this.iconAutoLock && this.canLockIconName(picked) && !this.lockedIcons.has(picked)) {
                    await this.lockServerIcon(picked);
                    if (!this.element.isConnected || !this.hasTreeRootTarget) {
                        return;
                    }
                    const activeEditor = this.treeRootTarget.querySelector('.lmb-node-editor');
                    if (activeEditor && activeEditor.dataset.editorFor === freshCtx.node.id) {
                        const iconInput = activeEditor.querySelector('[data-field="icon"]');
                        this.updateIconLockSlot(activeEditor, iconInput ? iconInput.value : '');
                    }
                }
            });
        });
    }

    draftStorageKey() {
        return `liveux_mb_draft:${this.codeValue}:${this.localeValue || 'global'}`;
    }

    checkLocalDraft() {
        this.pendingDraft = null;
        if (!this.saveUrlValue || this.hasHiddenInputTarget) {
            return;
        }
        try {
            const raw = window.localStorage?.getItem(this.draftStorageKey());
            if (!raw) {
                return;
            }
            if (raw.length > MAX_IMPORT_FILE_BYTES * 2) {
                this.clearLocalDraft();
                return;
            }
            const parsed = JSON.parse(raw);
            if (!parsed || !Array.isArray(parsed.items)) {
                this.clearLocalDraft();
                return;
            }
            const sanitized = this.sanitizeImportedTree(parsed.items, this.maxDepthValue, MAX_SERVER_NODES);
            const canonicalCurrent = this.sanitizeImportedTree(this.items, this.maxDepthValue, MAX_SERVER_NODES);
            if (JSON.stringify(sanitized) !== JSON.stringify(canonicalCurrent)) {
                this.pendingDraft = {
                    savedAt: typeof parsed.savedAt === 'string' ? parsed.savedAt : '',
                    items: sanitized,
                };
            } else {
                this.clearLocalDraft();
            }
        } catch {
            this.pendingDraft = null;
            this.clearLocalDraft();
        }
    }

    persistLocalDraft() {
        if (!this.saveUrlValue || this.hasHiddenInputTarget || !this.dirty) {
            return;
        }
        if (this.pendingDraft) {
            this.pendingDraft = null;
            this.renderDraftBanner();
        }
        try {
            window.localStorage?.setItem(this.draftStorageKey(), JSON.stringify({
                savedAt: new Date().toISOString(),
                items: this.items,
            }));
        } catch {
            // Ignore quota/privacy storage errors.
        }
    }

    clearLocalDraft() {
        this.pendingDraft = null;
        try {
            window.localStorage?.removeItem(this.draftStorageKey());
        } catch {
            // Ignore storage errors.
        }
    }

    clearAllLocalDraftsForCode(code) {
        if (code === this.codeValue) {
            this.pendingDraft = null;
        }
        try {
            const storage = window.localStorage;
            if (!storage || typeof storage.length !== 'number') {
                return;
            }
            const prefix = `liveux_mb_draft:${code}:`;
            const keysToRemove = [];
            for (let i = 0; i < storage.length; i++) {
                const key = storage.key(i);
                if (typeof key === 'string' && key.startsWith(prefix)) {
                    keysToRemove.push(key);
                }
            }
            keysToRemove.forEach((key) => storage.removeItem(key));
        } catch {
            // Ignore storage errors.
        }
    }

    renderDraftBanner() {
        if (!this.hasDraftBannerTarget) {
            return;
        }
        if (!this.pendingDraft) {
            this.draftBannerTarget.hidden = true;
            this.draftBannerTarget.innerHTML = '';
            return;
        }
        this.draftBannerTarget.hidden = false;
        this.draftBannerTarget.innerHTML = `
            <span class="lmb-notice-text">${this.svgIcon('clock', 14)} ${this.escapeHtml(this.t('draft_notice', 'Kaydedilmemiş yerel taslak bulundu'))}</span>
            <div class="lmb-toolbar-group">
                <button class="lmb-btn lmb-btn-sm lmb-btn-primary" type="button" data-restore-draft>${this.escapeHtml(this.t('restore_draft', 'Taslağı Geri Yükle'))}</button>
                <button class="lmb-btn lmb-btn-sm lmb-btn-ghost" type="button" data-discard-draft>${this.escapeHtml(this.t('discard_draft', 'Yoksay'))}</button>
            </div>
        `;
        this.draftBannerTarget.querySelector('[data-restore-draft]')?.addEventListener('click', () => {
            if (!this.pendingDraft) {
                return;
            }
            this.pushHistory();
            this.items = this.sanitizeImportedTree(this.pendingDraft.items, this.maxDepthValue, MAX_SERVER_NODES);
            this.pendingDraft = null;
            this.brokenIds.clear();
            this.staleLabels = {};
            this.resetTransientUiState({ clearSearch: true, clearCollapsed: true });
            this.renderTree();
            this.showToast(this.t('draft_restored_toast', 'Taslak geri yüklendi'));
        });
        this.draftBannerTarget.querySelector('[data-discard-draft]')?.addEventListener('click', () => {
            this.clearLocalDraft();
            this.renderDraftBanner();
        });
    }

    openPreviewModal() {
        if (!this.hasUtilityModalTarget) {
            return;
        }
        this.flushPendingSync();
        const active = this.captureActiveTriggerEl();
        this.closeMenuSwitcher();
        this.closeContextMenu();
        this.closeMoveModal();
        this.lastModalTriggerEl = active;
        this.previewPreset = 'navbar';
        this.previewRole = 'all';
        this.previewDate = '';
        this.previewMegaIndex = 0;
        this.renderPreviewModal();
    }

    renderPreviewModal() {
        if (!this.hasUtilityModalTarget) {
            return;
        }
        const now = this.previewDate ? (this.parseScheduleDate(this.previewDate) || new Date()) : new Date();
        const isMobile = this.previewPreset === 'mobile';
        const isRoleVisible = (item) => {
            const roles = Array.isArray(item.roles) ? item.roles : [];
            if (!roles.length || this.previewRole === 'all') {
                return true;
            }
            if (this.previewRole === 'guest') {
                return roles.includes('IS_GUEST') || roles.includes('PUBLIC_ACCESS');
            }
            if (this.previewRole === 'auth') {
                return roles.includes('IS_AUTHENTICATED_FULLY')
                    || roles.includes('IS_AUTHENTICATED_REMEMBERED')
                    || roles.includes('IS_AUTHENTICATED')
                    || roles.includes('ROLE_USER')
                    || roles.includes('PUBLIC_ACCESS');
            }
            if (this.previewRole === 'admin') {
                return roles.some((r) => r !== 'IS_GUEST');
            }
            return true;
        };
        const isLiveVisible = (item) => {
            if (!item.visible) {
                return false;
            }
            if (isMobile && item.hideOnMobile) {
                return false;
            }
            if (!isMobile && item.hideOnDesktop) {
                return false;
            }
            if (!isRoleVisible(item)) {
                return false;
            }
            if (item.visibleFrom) {
                const fromDate = this.parseScheduleDate(item.visibleFrom);
                if (!fromDate || now < fromDate) {
                    return false;
                }
            }
            if (item.visibleUntil) {
                const untilDate = this.parseScheduleDate(item.visibleUntil, true);
                if (!untilDate || now > untilDate) {
                    return false;
                }
            }
            return true;
        };

        const renderDesktopList = (nodes, depth = 1) => {
            const visible = nodes.filter(isLiveVisible);
            if (!visible.length) {
                return '';
            }
            return `<ul class="lmb-preview-ul lmb-preview-lvl-${depth}">${visible.map((n) => {
                if (n.type === 'divider') {
                    return '<li class="lmb-preview-divider" role="separator"></li>';
                }
                if (n.type === 'heading') {
                    return `<li class="lmb-preview-li lmb-preview-heading"><span class="lmb-preview-heading-label">${this.escapeHtml(n.label)}</span>${n.children?.length ? renderDesktopList(n.children, depth + 1) : ''}</li>`;
                }
                return `
                    <li class="lmb-preview-li">
                        <span class="lmb-preview-link" role="button" tabindex="0">
                            ${n.icon ? this.renderIconPreview(n.icon, 13) : ''}
                            <span>${this.escapeHtml(n.label)}</span>
                            ${this.renderBadgeHTML(n)}
                        </span>
                        ${n.children?.length ? renderDesktopList(n.children, depth + 1) : ''}
                    </li>
                `;
            }).join('')}</ul>`;
        };

        const renderMegaPreview = () => {
            const roots = this.items.filter((n) => isLiveVisible(n) && n.type !== 'divider');
            if (!roots.length) {
                return `<div class="lmb-loading-box">${this.escapeHtml(this.t('empty_title', 'Menü boş'))}</div>`;
            }
            const safeIdx = Math.min(this.previewMegaIndex, roots.length - 1);
            const activeRoot = roots[safeIdx];
            const cols = (activeRoot.children || []).filter((c) => isLiveVisible(c) && c.type !== 'divider');
            const extra = activeRoot.extra && typeof activeRoot.extra === 'object' && !Array.isArray(activeRoot.extra) ? activeRoot.extra : {};
            const extraText = (v) => (v === null || v === undefined || v === false ? '' : String(v));
            const rawImg = extraText(extra.bannerImage).trim();
            const safeImg = rawImg !== '' && this.isSafeUrl(rawImg, { allowRelative: true, allowMailtoTel: false, allowFragmentOnly: false }) ? rawImg : '';
            const rawBannerUrl = extraText(extra.bannerUrl).trim();
            const safeBannerUrl = rawBannerUrl !== '' && this.isSafeUrl(rawBannerUrl, { allowRelative: true, allowMailtoTel: true, allowFragmentOnly: true }) ? rawBannerUrl : '';
            const bannerTitle = extraText(extra.bannerTitle).trim();
            const bannerText = extraText(extra.bannerText).trim();
            const bannerCta = extraText(extra.bannerCta).trim();
            const hasBanner = Boolean(bannerTitle !== '' || safeImg !== '' || bannerText !== '' || (safeBannerUrl !== '' && bannerCta !== ''));
            const colCount = ['2', '3', '4'].includes(String(extra.megaColumns ?? '')) ? String(extra.megaColumns) : '3';

            const tabs = roots.map((r, idx) => `
                <button class="lmb-btn lmb-btn-sm ${idx === safeIdx ? 'is-active' : 'lmb-btn-ghost'}" type="button" data-preview-mega-idx="${idx}" aria-pressed="${idx === safeIdx ? 'true' : 'false'}">
                    ${r.icon ? this.renderIconPreview(r.icon, 13) : ''}${this.escapeHtml(r.label)} ${this.renderBadgeHTML(r)}
                </button>
            `).join('');

            const gridHtml = cols.length
                ? `<div class="lmb-preview-mega-grid" style="--lmb-mega-cols:${colCount};">
                    ${cols.map((col) => `
                        <div>
                            <div class="lmb-preview-mega-col-title">${this.escapeHtml(col.label)}</div>
                            ${(col.children || []).filter(isLiveVisible).map((sub) => sub.type === 'divider'
                                ? '<div class="lmb-preview-divider"></div>'
                                : `<span class="lmb-preview-mega-link">${this.escapeHtml(sub.label)} ${this.renderBadgeHTML(sub)}</span>`
                            ).join('')}
                        </div>
                    `).join('')}
                   </div>`
                : `<div class="lmb-loading-box">${this.escapeHtml(this.t('mega_empty_hint', 'Bu üst öğenin alt sütunu yok'))}</div>`;

            const bannerHtml = hasBanner ? `
                <aside class="lmb-preview-banner">
                    ${safeImg !== '' ? `<img src="${this.escapeAttr(safeImg)}" alt="${this.escapeAttr(bannerTitle !== '' ? bannerTitle : activeRoot.label)}" />` : ''}
                    ${bannerTitle !== '' ? `<div class="lmb-preview-banner-title">${this.escapeHtml(bannerTitle)}</div>` : ''}
                    ${bannerText !== '' ? `<p class="lmb-preview-banner-text">${this.escapeHtml(bannerText)}</p>` : ''}
                    ${safeBannerUrl !== '' && bannerCta !== '' ? `<span class="lmb-preview-banner-cta">${this.escapeHtml(bannerCta)}</span>` : ''}
                </aside>
            ` : '';

            return `
                <div class="lmb-preview-navbar" style="min-height:auto;">
                    <div class="lmb-toolbar-group">${tabs}</div>
                    <div class="lmb-preview-mega-wrap ${hasBanner ? '' : 'no-banner'}">
                        ${gridHtml}
                        ${bannerHtml}
                    </div>
                </div>
            `;
        };

        const renderFooterPreview = () => {
            const cols = this.items.filter((n) => isLiveVisible(n) && n.type !== 'divider');
            if (!cols.length) {
                return `<div class="lmb-loading-box">${this.escapeHtml(this.t('empty_title', 'Menü boş'))}</div>`;
            }
            return `
                <div class="lmb-preview-footer-grid">
                    ${cols.map((col) => `
                        <div>
                            <div class="lmb-preview-footer-heading">${this.escapeHtml(col.label)}</div>
                            ${(col.children || []).filter((c) => isLiveVisible(c) && c.type !== 'divider').map((sub) => `
                                <span class="lmb-preview-footer-link">${this.escapeHtml(sub.label)} ${this.renderBadgeHTML(sub)}</span>
                            `).join('')}
                        </div>
                    `).join('')}
                </div>
            `;
        };

        const renderMobileList = (nodes, depth = 1) => {
            const visible = nodes.filter(isLiveVisible);
            if (!visible.length) {
                return '';
            }
            return visible.map((n) => {
                if (n.type === 'divider') {
                    return '<div class="lmb-preview-divider" role="separator"></div>';
                }
                return `
                    <div class="lmb-preview-mobile-item ${n.type === 'heading' ? 'is-heading' : ''}" style="padding-inline-start:${depth > 1 ? 16 : 0}px;">
                        <div class="lmb-preview-mobile-row">
                            <span style="display:inline-flex;align-items:center;gap:6px;">${n.icon ? this.renderIconPreview(n.icon, 13) : ''}${this.escapeHtml(n.label)}</span>
                            ${this.renderBadgeHTML(n)}
                        </div>
                        ${(n.extra?.description !== null && n.extra?.description !== undefined && n.extra?.description !== false && String(n.extra.description) !== '') ? `<div class="lmb-preview-mobile-desc">${this.escapeHtml(String(n.extra.description))}</div>` : ''}
                        ${n.children?.length ? renderMobileList(n.children, depth + 1) : ''}
                    </div>
                `;
            }).join('');
        };

        let contentHtml = '';
        if (this.previewPreset === 'mobile') {
            contentHtml = `<div class="lmb-preview-mobile-shell">${renderMobileList(this.items) || `<div class="lmb-loading-box">${this.escapeHtml(this.t('empty_title', 'Menü boş'))}</div>`}</div>`;
        } else if (this.previewPreset === 'mega') {
            contentHtml = renderMegaPreview();
        } else if (this.previewPreset === 'footer') {
            contentHtml = renderFooterPreview();
        } else {
            contentHtml = `<nav class="lmb-preview-navbar" aria-label="${this.escapeAttr(this.menuTitle || this.codeValue || this.t('preview', 'Önizle'))}">${renderDesktopList(this.items) || `<div class="lmb-loading-box">${this.escapeHtml(this.t('empty_title', 'Menü boş'))}</div>`}</nav>`;
        }

        const bindMegaTabs = (container) => {
            container.querySelectorAll('[data-preview-mega-idx]').forEach((btn) => {
                btn.addEventListener('click', () => {
                    this.previewMegaIndex = Number(btn.dataset.previewMegaIdx) || 0;
                    this.renderPreviewModal();
                    if (this.hasUtilityModalTarget) {
                        this.utilityModalTarget.querySelector(`[data-preview-mega-idx="${this.escapeSelector(String(this.previewMegaIndex))}"]`)?.focus();
                    }
                });
            });
        };

        const existingBody = !this.utilityModalTarget.hidden
            ? this.utilityModalTarget.querySelector('[data-preview-body]')
            : null;

        if (existingBody) {
            existingBody.innerHTML = contentHtml;
            this.utilityModalTarget.querySelectorAll('[data-preview-preset]').forEach((btn) => {
                const isActive = btn.dataset.previewPreset === this.previewPreset;
                btn.classList.toggle('is-active', isActive);
                btn.setAttribute('aria-pressed', isActive ? 'true' : 'false');
            });
            const dateInput = this.utilityModalTarget.querySelector('[data-preview-date]');
            if (dateInput && dateInput.value !== this.previewDate) {
                dateInput.value = this.previewDate;
            }
            const resetBtn = this.utilityModalTarget.querySelector('[data-preview-date-reset]');
            if (resetBtn) {
                resetBtn.hidden = !this.previewDate;
            }
            bindMegaTabs(existingBody);
            return;
        }

        this.utilityModalTarget.hidden = false;
        this.utilityModalTarget.innerHTML = `
            <div class="lmb-modal lmb-modal-wide" role="dialog" aria-modal="true" aria-label="${this.escapeAttr(this.t('preview', 'Önizle'))}">
                <div class="lmb-modal-header">
                    <div class="lmb-card-title">${this.svgIcon('eye', 15)} ${this.escapeHtml(this.t('preview', 'Önizle'))}</div>
                    <button class="lmb-btn lmb-btn-icon lmb-btn-ghost" type="button" data-utility-close aria-label="${this.escapeAttr(this.t('cancel', 'Kapat'))}">${this.svgIcon('x', 15)}</button>
                </div>
                <div class="lmb-preview-sim-bar">
                    <div class="lmb-preview-sim-group">
                        <button class="lmb-btn lmb-btn-sm ${this.previewPreset === 'navbar' ? 'is-active' : ''}" type="button" data-preview-preset="navbar" aria-pressed="${this.previewPreset === 'navbar' ? 'true' : 'false'}">${this.escapeHtml(this.t('preview_preset_navbar', 'Navbar'))}</button>
                        <button class="lmb-btn lmb-btn-sm ${this.previewPreset === 'mega' ? 'is-active' : ''}" type="button" data-preview-preset="mega" aria-pressed="${this.previewPreset === 'mega' ? 'true' : 'false'}">${this.escapeHtml(this.t('preview_preset_mega', 'Mega Menü'))}</button>
                        <button class="lmb-btn lmb-btn-sm ${this.previewPreset === 'footer' ? 'is-active' : ''}" type="button" data-preview-preset="footer" aria-pressed="${this.previewPreset === 'footer' ? 'true' : 'false'}">${this.escapeHtml(this.t('preview_preset_footer', 'Footer'))}</button>
                        <button class="lmb-btn lmb-btn-sm ${this.previewPreset === 'mobile' ? 'is-active' : ''}" type="button" data-preview-preset="mobile" aria-pressed="${this.previewPreset === 'mobile' ? 'true' : 'false'}">${this.escapeHtml(this.t('preview_preset_mobile', 'Mobil'))}</button>
                    </div>
                    <label class="lmb-preview-sim-group">
                        <span>${this.escapeHtml(this.t('preview_role', 'Rol'))}:</span>
                        <select class="lmb-select" data-preview-role>
                            <option value="all" ${this.previewRole === 'all' ? 'selected' : ''}>${this.escapeHtml(this.t('preview_role_all', 'Tümü'))}</option>
                            <option value="guest" ${this.previewRole === 'guest' ? 'selected' : ''}>${this.escapeHtml(this.t('preview_role_guest', 'Misafir'))}</option>
                            <option value="auth" ${this.previewRole === 'auth' ? 'selected' : ''}>${this.escapeHtml(this.t('preview_role_auth', 'Üye'))}</option>
                            <option value="admin" ${this.previewRole === 'admin' ? 'selected' : ''}>${this.escapeHtml(this.t('preview_role_admin', 'Yönetici'))}</option>
                        </select>
                    </label>
                    <div class="lmb-preview-sim-group">
                        <label class="lmb-preview-sim-group">
                            <span>${this.escapeHtml(this.t('preview_time', 'Tarih'))}:</span>
                            <input class="lmb-input" type="datetime-local" data-preview-date value="${this.escapeAttr(this.previewDate)}" />
                        </label>
                        <button class="lmb-btn lmb-btn-sm lmb-btn-ghost" type="button" data-preview-date-reset ${this.previewDate ? '' : 'hidden'}>${this.escapeHtml(this.t('preview_now', 'Şimdi'))}</button>
                    </div>
                </div>
                <div class="lmb-utility-body" data-preview-body>${contentHtml}</div>
            </div>
        `;

        this.bindUtilityModalChrome('preview');
        this.utilityModalTarget.querySelectorAll('[data-preview-preset]').forEach((btn) => {
            btn.addEventListener('click', () => {
                this.previewPreset = btn.dataset.previewPreset;
                this.renderPreviewModal();
            });
        });
        this.utilityModalTarget.querySelector('[data-preview-role]')?.addEventListener('change', (e) => {
            this.previewRole = e.currentTarget.value;
            this.renderPreviewModal();
        });
        this.utilityModalTarget.querySelector('[data-preview-date]')?.addEventListener('change', (e) => {
            this.previewDate = e.currentTarget.value || '';
            this.renderPreviewModal();
        });
        this.utilityModalTarget.querySelector('[data-preview-date-reset]')?.addEventListener('click', () => {
            this.previewDate = '';
            this.renderPreviewModal();
            this.utilityModalTarget.querySelector('[data-preview-date]')?.focus();
        });
        bindMegaTabs(this.utilityModalTarget);
    }

    async openRevisionsModal() {
        if (!this.hasUtilityModalTarget || !this.revisionsUrlValue) {
            return;
        }
        this.flushPendingSync();
        const active = this.captureActiveTriggerEl();
        this.closeMenuSwitcher();
        this.closeContextMenu();
        this.closeMoveModal();
        this.lastModalTriggerEl = active;
        if (this.revisionsAbortController) {
            this.revisionsAbortController.abort();
        }
        const ctrl = new AbortController();
        this.revisionsAbortController = ctrl;
        const reqCode = this.codeValue;
        const reqLocale = this.localeValue;

        this.utilityModalTarget.hidden = false;
        this.utilityModalTarget.innerHTML = `
            <div class="lmb-modal" role="dialog" aria-modal="true" aria-label="${this.escapeAttr(this.t('history', 'Geçmiş'))}">
                <div class="lmb-modal-header">
                    <div class="lmb-card-title">${this.svgIcon('history', 15)} ${this.escapeHtml(this.t('history', 'Geçmiş'))}</div>
                    <button class="lmb-btn lmb-btn-icon lmb-btn-ghost" type="button" data-utility-close aria-label="${this.escapeAttr(this.t('cancel', 'Kapat'))}">${this.svgIcon('x', 15)}</button>
                </div>
                <div class="lmb-utility-body" data-revisions-body>
                    <div class="lmb-loading-box">${this.escapeHtml(this.t('loading', 'Yükleniyor...'))}</div>
                </div>
            </div>
        `;
        this.bindUtilityModalChrome('revisions');

        try {
            const safeBaseRevUrl = this.resolveSameOriginApiUrl(this.revisionsUrlValue);
            if (!safeBaseRevUrl) {
                throw new Error('Blocked unsafe API URL');
            }
            let revFetchUrl = safeBaseRevUrl;
            if (typeof window !== 'undefined' && typeof window.location?.origin === 'string' && window.location.origin !== '' && window.location.origin !== 'null') {
                const urlObj = new URL(safeBaseRevUrl, window.location.origin);
                if (reqLocale) {
                    urlObj.searchParams.set('locale', reqLocale);
                } else {
                    urlObj.searchParams.delete('locale');
                }
                revFetchUrl = this.resolveSameOriginApiUrl(urlObj.href) || (urlObj.pathname + urlObj.search + urlObj.hash);
            } else {
                const hashIdx = safeBaseRevUrl.indexOf('#');
                const pathAndQuery = hashIdx === -1 ? safeBaseRevUrl : safeBaseRevUrl.slice(0, hashIdx);
                const hashSuffix = hashIdx === -1 ? '' : safeBaseRevUrl.slice(hashIdx);
                const qIdx = pathAndQuery.indexOf('?');
                const pathname = qIdx === -1 ? pathAndQuery : pathAndQuery.slice(0, qIdx);
                const sp = new URLSearchParams(qIdx === -1 ? '' : pathAndQuery.slice(qIdx + 1));
                if (reqLocale) {
                    sp.set('locale', reqLocale);
                } else {
                    sp.delete('locale');
                }
                const qs = sp.toString();
                revFetchUrl = `${pathname}${qs ? `?${qs}` : ''}${hashSuffix}`;
            }
            const response = await fetch(revFetchUrl, {
                headers: { Accept: 'application/json', 'X-Requested-With': 'XMLHttpRequest' },
                signal: ctrl.signal,
            });
            if (!response.ok) {
                throw new Error('HTTP ' + response.status);
            }
            const data = await response.json();
            if (!this.element.isConnected || !this.hasUtilityModalTarget || this.revisionsAbortController !== ctrl || this.codeValue !== reqCode || this.localeValue !== reqLocale || this.utilityModalTarget.hidden) {
                return;
            }
            const revisions = Array.isArray(data.revisions) ? data.revisions : [];
            const body = this.utilityModalTarget.querySelector('[data-revisions-body]');
            if (!body) {
                return;
            }
            if (!revisions.length) {
                body.innerHTML = `<div class="lmb-loading-box">${this.escapeHtml(this.t('history_empty', 'Henüz kayıtlı geçmiş sürüm yok'))}</div>`;
                return;
            }
            body.innerHTML = revisions.map((rev, idx) => {
                const compareWith = idx === 0 ? this.items : (Array.isArray(revisions[idx - 1]?.items) ? revisions[idx - 1].items : this.items);
                const diff = this.computeTreeDiff(Array.isArray(rev.items) ? rev.items : [], compareWith);
                const hasDiffLines = diff.addedLabels.length + diff.removedLabels.length + diff.changedLabels.length > 0;
                const savedAtDate = rev.savedAt ? new Date(rev.savedAt) : null;
                const savedAtText = savedAtDate && !Number.isNaN(savedAtDate.getTime())
                    ? savedAtDate.toLocaleString()
                    : String(rev.savedAt || '—');
                const diffHtml = `
                    <span class="lmb-diff-chips">
                        ${diff.added > 0 ? `<span class="lmb-diff-chip is-added">+${diff.added} ${this.escapeHtml(this.t('diff_added', 'eklendi'))}</span>` : ''}
                        ${diff.removed > 0 ? `<span class="lmb-diff-chip is-removed">-${diff.removed} ${this.escapeHtml(this.t('diff_removed', 'silindi'))}</span>` : ''}
                        ${diff.changed > 0 ? `<span class="lmb-diff-chip is-changed">~${diff.changed} ${this.escapeHtml(this.t('diff_changed', 'değişti'))}</span>` : ''}
                    </span>
                `;
                const detailsHtml = hasDiffLines ? `
                    <div class="lmb-rev-diff-details" data-rev-details="${idx}" hidden>
                        ${diff.addedLabels.map((lbl) => `<div class="lmb-diff-line is-added"><strong>+</strong> ${this.escapeHtml(lbl)}</div>`).join('')}
                        ${diff.removedLabels.map((lbl) => `<div class="lmb-diff-line is-removed"><strong>−</strong> ${this.escapeHtml(lbl)}</div>`).join('')}
                        ${diff.changedLabels.map((lbl) => `<div class="lmb-diff-line is-changed"><strong>~</strong> ${this.escapeHtml(lbl)}</div>`).join('')}
                    </div>
                ` : '';
                return `
                    <div class="lmb-rev-card">
                        <div class="lmb-rev-top">
                            <div class="lmb-move-target-meta">
                                <div class="lmb-rev-meta-row">
                                    <strong>${this.escapeHtml(savedAtText)}</strong>
                                    ${rev.savedBy ? `<span class="lmb-rev-author" title="${this.escapeAttr(this.t('saved_by', 'Kaydeden'))}">${this.svgIcon('user', 11)} ${this.escapeHtml(rev.savedBy)}</span>` : ''}
                                </div>
                                <div class="lmb-rev-meta-row">
                                    <span class="lmb-move-breadcrumb">${this.escapeHtml(String(Number(rev.itemCount) || 0))} ${this.escapeHtml(this.t('items_unit', 'öğe'))}</span>
                                    ${diffHtml}
                                </div>
                            </div>
                            <div class="lmb-toolbar-group">
                                ${hasDiffLines ? `<button class="lmb-btn lmb-btn-sm lmb-btn-ghost" type="button" data-toggle-rev-diff="${idx}" aria-expanded="false">${this.escapeHtml(this.t('diff_details', 'Detay'))}</button>` : ''}
                                <button class="lmb-btn lmb-btn-sm" type="button" data-restore-rev="${idx}">${this.escapeHtml(this.t('restore_revision', 'Bu Sürüme Dön'))}</button>
                            </div>
                        </div>
                        ${detailsHtml}
                    </div>
                `;
            }).join('');

            body.querySelectorAll('[data-toggle-rev-diff]').forEach((btn) => {
                btn.addEventListener('click', () => {
                    const panel = body.querySelector(`[data-rev-details="${this.escapeSelector(btn.dataset.toggleRevDiff)}"]`);
                    if (panel) {
                        panel.hidden = !panel.hidden;
                        btn.setAttribute('aria-expanded', panel.hidden ? 'false' : 'true');
                    }
                });
            });

            body.querySelectorAll('[data-restore-rev]').forEach((btn) => {
                btn.addEventListener('click', () => {
                    const rev = revisions[Number(btn.dataset.restoreRev)];
                    if (!rev || !Array.isArray(rev.items)) {
                        return;
                    }
                    this.pushHistory();
                    this.items = this.sanitizeImportedTree(rev.items, this.maxDepthValue, MAX_SERVER_NODES);
                    this.brokenIds.clear();
                    this.staleLabels = {};
                    this.resetTransientUiState({ clearSearch: true, clearCollapsed: true });
                    this.renderTree();
                    this.showToast(this.t('restored_toast', 'Sürüm geri yüklendi'));
                });
            });
        } catch (err) {
            if (err?.name === 'AbortError' || !this.element.isConnected || !this.hasUtilityModalTarget || this.revisionsAbortController !== ctrl || this.utilityModalTarget.hidden) {
                return;
            }
            const body = this.utilityModalTarget.querySelector('[data-revisions-body]');
            if (body) {
                body.innerHTML = `<div class="lmb-loading-box">${this.escapeHtml(this.t('load_error', 'Yükleme başarısız'))}</div>`;
            }
        } finally {
            if (this.revisionsAbortController === ctrl) {
                this.revisionsAbortController = null;
            }
        }
    }

    bindUtilityModalChrome(modalType = null) {
        if (!this.hasUtilityModalTarget) {
            return;
        }
        this.activeUtilityModalType = modalType;
        const modal = this.utilityModalTarget;
        modal.onclick = (e) => {
            if (e.target === modal) {
                this.closeUtilityModal();
            }
        };
        modal.onkeydown = (e) => this.handleModalTabTrap(e, modal);
        const closeBtns = modal.querySelectorAll('[data-utility-close]');
        closeBtns.forEach((btn) => btn.addEventListener('click', () => this.closeUtilityModal()));
        this.scheduleFocus(() => closeBtns[0]?.focus());
    }

    handleModalTabTrap(e, modal) {
        if (e.key !== 'Tab' || !modal || modal.hidden) {
            return;
        }
        const focusable = Array.from(
            modal.querySelectorAll('button:not(:disabled):not([hidden]), input:not(:disabled):not([hidden]), select:not(:disabled):not([hidden]), textarea:not(:disabled):not([hidden]), a[href], [tabindex]:not([tabindex="-1"])'),
        ).filter((el) => el.offsetParent !== null);
        if (!focusable.length) {
            return;
        }
        const first = focusable[0];
        const last = focusable[focusable.length - 1];
        if (e.shiftKey) {
            if (document.activeElement === first || !modal.contains(document.activeElement)) {
                e.preventDefault();
                last.focus();
            }
        } else if (document.activeElement === last || !modal.contains(document.activeElement)) {
            e.preventDefault();
            first.focus();
        }
    }

    closeUtilityModal() {
        const wasOpen = this.hasUtilityModalTarget && !this.utilityModalTarget.hidden;
        if (this.activeUtilityModalType === 'clone') {
            this.abortPendingClone();
        }
        this.activeUtilityModalType = null;
        if (this.revisionsAbortController) {
            this.revisionsAbortController.abort();
            this.revisionsAbortController = null;
        }
        if (this.hasUtilityModalTarget) {
            this.utilityModalTarget.onclick = null;
            this.utilityModalTarget.onkeydown = null;
            this.utilityModalTarget.hidden = true;
            this.utilityModalTarget.innerHTML = '';
        }
        if (wasOpen && this.lastModalTriggerEl && this.lastModalTriggerEl.isConnected) {
            this.lastModalTriggerEl.focus();
        }
        if (wasOpen) {
            this.lastModalTriggerEl = null;
        }
    }

    computeTreeDiff(olderList, newerList) {
        const stableMapString = (obj) => {
            if (!obj || typeof obj !== 'object' || Array.isArray(obj)) {
                return '';
            }
            const keys = Object.keys(obj).sort();
            return keys.length ? JSON.stringify(keys.map((k) => [k, obj[k]])) : '';
        };
        const flatten = (list, parentId = null, map = new Map(), depth = 1) => {
            if (!Array.isArray(list) || depth > 12) {
                return map;
            }
            list.forEach((n, idx) => {
                if (!n || typeof n !== 'object' || Array.isArray(n)) {
                    return;
                }
                const nodeId = String(n.id ?? '');
                map.set(nodeId, {
                    parentId,
                    type: n.type || 'custom',
                    label: this.displayLabel(n),
                    url: String(n.url ?? ''),
                    visible: Boolean(n.visible),
                    badge: String(n.badge ?? ''),
                    badgeVariant: n.badgeVariant || 'new',
                    badgeColor: n.badgeColor || '',
                    icon: n.icon || '',
                    target: n.target || '_self',
                    roles: Array.isArray(n.roles) ? n.roles.join(',') : '',
                    dynamic: Boolean(n.dynamic),
                    hideOnMobile: Boolean(n.hideOnMobile),
                    hideOnDesktop: Boolean(n.hideOnDesktop),
                    syncLabel: Boolean(n.syncLabel),
                    syncBadge: Boolean(n.syncBadge),
                    visibilityExpression: n.visibilityExpression || '',
                    cssClass: n.cssClass || '',
                    visibleFrom: n.visibleFrom || '',
                    visibleUntil: n.visibleUntil || '',
                    attributes: stableMapString(n.attributes),
                    extra: stableMapString(n.extra),
                    index: idx,
                });
                if (Array.isArray(n.children) && n.children.length) {
                    flatten(n.children, nodeId, map, depth + 1);
                }
            });
            return map;
        };
        const oldMap = flatten(olderList);
        const newMap = flatten(newerList);
        const addedLabels = [];
        const removedLabels = [];
        const changedLabels = [];

        newMap.forEach((nVal, id) => {
            if (!oldMap.has(id)) {
                addedLabels.push(nVal.label);
            } else {
                const oVal = oldMap.get(id);
                const changed = oVal.parentId !== nVal.parentId
                    || oVal.type !== nVal.type
                    || oVal.label !== nVal.label
                    || oVal.url !== nVal.url
                    || oVal.visible !== nVal.visible
                    || oVal.badge !== nVal.badge
                    || oVal.badgeVariant !== nVal.badgeVariant
                    || oVal.badgeColor !== nVal.badgeColor
                    || oVal.icon !== nVal.icon
                    || oVal.target !== nVal.target
                    || oVal.roles !== nVal.roles
                    || oVal.dynamic !== nVal.dynamic
                    || oVal.hideOnMobile !== nVal.hideOnMobile
                    || oVal.hideOnDesktop !== nVal.hideOnDesktop
                    || oVal.syncLabel !== nVal.syncLabel
                    || oVal.syncBadge !== nVal.syncBadge
                    || oVal.visibilityExpression !== nVal.visibilityExpression
                    || oVal.cssClass !== nVal.cssClass
                    || oVal.visibleFrom !== nVal.visibleFrom
                    || oVal.visibleUntil !== nVal.visibleUntil
                    || oVal.attributes !== nVal.attributes
                    || oVal.extra !== nVal.extra
                    || oVal.index !== nVal.index;
                if (changed) {
                    changedLabels.push(oVal.label !== nVal.label ? `${oVal.label} → ${nVal.label}` : nVal.label);
                }
            }
        });
        oldMap.forEach((oVal, id) => {
            if (!newMap.has(id)) {
                removedLabels.push(oVal.label);
            }
        });

        return {
            added: addedLabels.length,
            removed: removedLabels.length,
            changed: changedLabels.length,
            addedLabels,
            removedLabels,
            changedLabels,
        };
    }

    /* ---------------- Context Menu, A-Z Sorting, Status Filter Pills & Multi-Locale Tabs ---------------- */
    openContextMenu(nodeId, clientX, clientY) {
        if (!this.hasContextMenuTarget || !nodeId) {
            return;
        }
        const ctx = this.findNodeContext(nodeId);
        if (!ctx) {
            return;
        }
        this.closeMenuSwitcher();
        this.contextMenuNodeId = nodeId;
        const canAddChild = ctx.node.type !== 'divider' && ctx.depth < this.maxDepthValue;
        const hasSortableChildren = Array.isArray(ctx.node.children) && ctx.node.children.length >= 2;
        const rawUrl = String(ctx.node.url ?? '').trim();
        const safeOpenUrl = ctx.node.type !== 'divider'
            && ctx.node.type !== 'heading'
            && rawUrl !== ''
            && this.isSafeUrl(rawUrl, { allowRelative: true, allowMailtoTel: false, allowFragmentOnly: false });

        this.contextMenuTarget.hidden = false;
        this.contextMenuTarget.innerHTML = `
            <button class="lmb-ctx-item" role="menuitem" type="button" data-ctx-action="add-child" ${!canAddChild ? 'disabled' : ''}>${this.svgIcon('corner-down-right', 13)} ${this.escapeHtml(this.t('ctx_add_child', 'İçine Alt Öğe Ekle'))}</button>
            <button class="lmb-ctx-item" role="menuitem" type="button" data-ctx-action="add-after">${this.svgIcon('arrow-down', 13)} ${this.escapeHtml(this.t('ctx_add_after', 'Altına Öğe Ekle'))}</button>
            <div class="lmb-ctx-sep" role="separator"></div>
            <button class="lmb-ctx-item" role="menuitem" type="button" data-ctx-action="sort-asc" ${!hasSortableChildren ? 'disabled' : ''}>${this.svgIcon('arrow-up', 13)} ${this.escapeHtml(this.t('ctx_sort_asc', 'Alt Öğeleri A→Z Sırala'))}</button>
            <button class="lmb-ctx-item" role="menuitem" type="button" data-ctx-action="sort-desc" ${!hasSortableChildren ? 'disabled' : ''}>${this.svgIcon('arrow-down', 13)} ${this.escapeHtml(this.t('ctx_sort_desc', 'Alt Öğeleri Z→A Sırala'))}</button>
            <div class="lmb-ctx-sep" role="separator"></div>
            <button class="lmb-ctx-item" role="menuitem" type="button" data-ctx-action="toggle-visible">${this.svgIcon('eye', 13)} ${this.escapeHtml(this.t('ctx_toggle_visible', 'Gizle / Göster'))}</button>
            <button class="lmb-ctx-item" role="menuitem" type="button" data-ctx-action="duplicate">${this.svgIcon('copy', 13)} ${this.escapeHtml(this.t('duplicate', 'Kopyala'))}</button>
            <button class="lmb-ctx-item" role="menuitem" type="button" data-ctx-action="move-modal">${this.svgIcon('move', 13)} ${this.escapeHtml(this.t('move_to', 'Konuma taşı...'))}</button>
            ${safeOpenUrl ? `<button class="lmb-ctx-item" role="menuitem" type="button" data-ctx-action="open-link">${this.svgIcon('external-link', 13)} ${this.escapeHtml(this.t('ctx_open_link', 'Yeni Sekmede Aç'))}</button>` : ''}
            <div class="lmb-ctx-sep" role="separator"></div>
            <button class="lmb-ctx-item is-danger" role="menuitem" type="button" data-ctx-action="delete">${this.svgIcon('trash', 13)} ${this.escapeHtml(this.t('delete_items', 'Sil'))}</button>
        `;

        this.contextMenuTarget.style.left = '0px';
        this.contextMenuTarget.style.top = '0px';
        const rect = this.contextMenuTarget.getBoundingClientRect();
        const left = Math.max(8, Math.min(clientX, window.innerWidth - rect.width - 12));
        const top = Math.max(8, Math.min(clientY, window.innerHeight - rect.height - 12));
        this.contextMenuTarget.style.left = `${left}px`;
        this.contextMenuTarget.style.top = `${top}px`;
        this.contextMenuTarget.onkeydown = (e) => {
            if (e.key === 'Tab') {
                this.closeContextMenu();
                return;
            }
            const items = Array.from(this.contextMenuTarget.querySelectorAll('[role="menuitem"]:not(:disabled)'));
            if (!items.length) {
                return;
            }
            const cur = items.indexOf(document.activeElement);
            if (e.key === 'ArrowDown') {
                e.preventDefault();
                items[(cur + 1 + items.length) % items.length].focus();
            } else if (e.key === 'ArrowUp') {
                e.preventDefault();
                items[(cur - 1 + items.length) % items.length].focus();
            } else if (e.key === 'Home') {
                e.preventDefault();
                items[0].focus();
            } else if (e.key === 'End') {
                e.preventDefault();
                items[items.length - 1].focus();
            }
        };
        this.bindContextDismissListeners();
        this.scheduleFocus(() => {
            if (this.hasContextMenuTarget) {
                this.contextMenuTarget.querySelector('[role="menuitem"]:not(:disabled)')?.focus();
            }
        });

        this.contextMenuTarget.querySelectorAll('[data-ctx-action]').forEach((btn) => {
            btn.addEventListener('click', (e) => {
                e.stopPropagation();
                const action = btn.dataset.ctxAction;
                this.closeContextMenu();
                const freshCtx = this.findNodeContext(nodeId);
                if (!freshCtx) {
                    return;
                }
                if (action === 'add-child') {
                    this.addChildNode(nodeId);
                } else if (action === 'add-after') {
                    this.addSiblingAfter(nodeId);
                } else if (action === 'sort-asc') {
                    this.sortNodeChildren(nodeId, 'asc');
                } else if (action === 'sort-desc') {
                    this.sortNodeChildren(nodeId, 'desc');
                } else if (action === 'toggle-visible') {
                    this.pushHistory();
                    freshCtx.node.visible = !freshCtx.node.visible;
                    this.renderTree();
                    this.restoreTreeFocus(nodeId);
                } else if (action === 'duplicate') {
                    this.duplicateNodeById(nodeId);
                } else if (action === 'move-modal') {
                    this.openMoveModal(nodeId);
                } else if (action === 'open-link') {
                    const freshUrl = String(freshCtx.node.url ?? '').trim();
                    if (freshUrl && this.isSafeUrl(freshUrl, { allowRelative: true, allowMailtoTel: false, allowFragmentOnly: false })) {
                        const opened = window.open(freshUrl, '_blank', 'noopener,noreferrer');
                        if (opened) {
                            try {
                                opened.opener = null;
                            } catch {
                                // Cross-origin window proxy may forbid assignment when noopener already isolated it.
                            }
                        }
                    }
                    this.restoreTreeFocus(nodeId);
                } else if (action === 'delete') {
                    const nextSiblingId = freshCtx.list[freshCtx.index + 1]?.id || freshCtx.list[freshCtx.index - 1]?.id || freshCtx.parent?.id || null;
                    this.pushHistory();
                    freshCtx.list.splice(freshCtx.index, 1);
                    if (this.openEditorId && !this.findNodeContext(this.openEditorId)) {
                        this.openEditorId = null;
                        this.customRolesModeForId = null;
                        this.closeIconPickerState();
                    }
                    this.renderTree();
                    this.restoreTreeFocus(nextSiblingId);
                }
            });
        });
    }

    closeContextMenu(restoreFocus = false) {
        const restoreNodeId = restoreFocus ? this.contextMenuNodeId : null;
        this.contextMenuNodeId = null;
        this.unbindContextDismissListeners();
        if (this.hasContextMenuTarget) {
            this.contextMenuTarget.onkeydown = null;
            this.contextMenuTarget.hidden = true;
            this.contextMenuTarget.innerHTML = '';
        }
        if (restoreNodeId && this.hasTreeRootTarget) {
            this.treeRootTarget.querySelector(`[data-card-id="${this.escapeSelector(restoreNodeId)}"]`)?.focus();
        }
    }

    bindContextDismissListeners() {
        if (typeof window !== 'undefined') {
            window.addEventListener('scroll', this.boundContextDismiss, true);
            window.addEventListener('resize', this.boundContextDismiss);
        }
        if (typeof document !== 'undefined') {
            document.addEventListener('contextmenu', this.boundContextDismiss);
        }
    }

    unbindContextDismissListeners() {
        if (typeof window !== 'undefined') {
            window.removeEventListener('scroll', this.boundContextDismiss, true);
            window.removeEventListener('resize', this.boundContextDismiss);
        }
        if (typeof document !== 'undefined') {
            document.removeEventListener('contextmenu', this.boundContextDismiss);
        }
    }

    addChildNode(parentId) {
        const ctx = this.findNodeContext(parentId);
        if (!ctx || ctx.node.type === 'divider' || ctx.depth >= this.maxDepthValue) {
            return;
        }
        this.flushPendingSync();
        this.pushHistory();
        this.clearActiveFilterForInsertion();
        const child = this.createNode({ type: 'custom', label: this.t('type_custom', 'Yeni Bağlantı'), url: '/' });
        ctx.node.children = ctx.node.children || [];
        ctx.node.children.push(child);
        this.movingNodeId = null;
        this.collapsedIds.delete(parentId);
        this.closeIconPickerState();
        this.customRolesModeForId = null;
        this.openEditorId = child.id;
        this.renderTree();
        this.highlightMovedNode(child.id);
    }

    addSiblingAfter(nodeId) {
        const ctx = this.findNodeContext(nodeId);
        if (!ctx) {
            return;
        }
        this.flushPendingSync();
        this.pushHistory();
        this.clearActiveFilterForInsertion();
        const sibling = this.createNode({ type: 'custom', label: this.t('type_custom', 'Yeni Bağlantı'), url: '/' });
        ctx.list.splice(ctx.index + 1, 0, sibling);
        this.movingNodeId = null;
        this.closeIconPickerState();
        this.customRolesModeForId = null;
        this.openEditorId = sibling.id;
        this.renderTree();
        this.highlightMovedNode(sibling.id);
    }

    sortNodeChildren(parentId, direction = 'asc') {
        const ctx = this.findNodeContext(parentId);
        if (!ctx || !Array.isArray(ctx.node.children) || ctx.node.children.length < 2) {
            return;
        }
        const sorted = this.getSortedByLabel(ctx.node.children, direction);
        const changed = sorted.some((item, idx) => item.id !== ctx.node.children[idx].id);
        if (!changed) {
            this.collapsedIds.delete(parentId);
            this.renderTree(false);
            this.restoreTreeFocus(parentId);
            return;
        }
        this.pushHistory();
        ctx.node.children.splice(0, ctx.node.children.length, ...sorted);
        this.collapsedIds.delete(parentId);
        this.renderTree();
        this.restoreTreeFocus(parentId);
        this.showToast(`${ctx.node.children.length} ${this.t('sorted_toast', 'öğe sıralandı')}`);
    }

    sortRootAz() {
        if (this.items.length < 2) {
            return;
        }
        const sorted = this.getSortedByLabel(this.items, 'asc');
        const changed = sorted.some((item, idx) => item.id !== this.items[idx].id);
        if (!changed) {
            return;
        }
        this.pushHistory();
        this.items.splice(0, this.items.length, ...sorted);
        this.renderTree();
        this.showToast(`${this.items.length} ${this.t('sorted_toast', 'öğe sıralandı')}`);
    }

    getSortedByLabel(list, direction = 'asc') {
        const factor = direction === 'desc' ? -1 : 1;
        return [...list].sort((a, b) => factor * String(a.label ?? '').localeCompare(String(b.label ?? ''), undefined, { numeric: true, sensitivity: 'base' }));
    }

    matchesStatusFilter(node, filterKey) {
        if (filterKey === 'hidden') {
            return !node.visible;
        }
        if (filterKey === 'scheduled') {
            return Boolean(node.visibleFrom || node.visibleUntil);
        }
        if (filterKey === 'broken') {
            return this.brokenIds.has(node.id);
        }
        if (filterKey === 'duplicate') {
            const key = this.getDuplicateKey(node);
            return Boolean(key && (this.duplicateKeys.get(key) || 0) > 1);
        }
        if (filterKey === 'dynamic') {
            return Boolean(node.dynamic);
        }
        return true;
    }

    computeCombinedFilter(list, rawQuery, filterKey) {
        const q = rawQuery.trim().toLowerCase();
        const visibleIds = new Set();
        const matchIds = new Set();

        const walk = (nodes) => {
            let anyVisible = false;
            nodes.forEach((node) => {
                const queryOk = q === ''
                    || this.displayLabel(node).toLowerCase().includes(q)
                    || String(node.url ?? '').toLowerCase().includes(q);
                const statusOk = filterKey === 'all' || this.matchesStatusFilter(node, filterKey);
                const selfMatch = queryOk && statusOk;
                if (selfMatch) {
                    matchIds.add(node.id);
                }
                const childVisible = Array.isArray(node.children) && node.children.length > 0 ? walk(node.children) : false;
                if (selfMatch || childVisible) {
                    visibleIds.add(node.id);
                    anyVisible = true;
                }
            });
            return anyVisible;
        };

        walk(list);
        return { visibleIds, matchIds };
    }

    renderFilterPills(precomputedCounts = null) {
        if (!this.hasFilterPillsTarget) {
            return;
        }
        const counts = precomputedCounts || this.computeTreeDiagnostics(this.items).statusCounts;

        const defs = [
            { key: 'hidden', label: this.t('filter_hidden', 'Gizli'), count: counts.hidden },
            { key: 'scheduled', label: this.t('filter_scheduled', 'Zamanlı'), count: counts.scheduled },
            { key: 'broken', label: this.t('filter_broken', 'Kırık'), count: counts.broken },
            { key: 'duplicate', label: this.t('filter_duplicate', 'Çift (2×)'), count: counts.duplicate },
            { key: 'dynamic', label: this.t('filter_dynamic', 'Canlı'), count: counts.dynamic },
        ].filter((d) => d.count > 0 || this.activeFilter === d.key);

        if (!defs.length) {
            this.activeFilter = 'all';
            if (this.lastFilterPillsSig !== 'empty' || !this.filterPillsTarget.hidden) {
                this.lastFilterPillsSig = 'empty';
                this.filterPillsTarget.hidden = true;
                this.filterPillsTarget.innerHTML = '';
            }
            return;
        }

        const pillsSig = `${this.activeFilter}|${defs.map((d) => `${d.key}:${d.count}`).join(',')}`;
        if (this.lastFilterPillsSig === pillsSig && !this.filterPillsTarget.hidden && this.filterPillsTarget.innerHTML !== '') {
            return;
        }
        this.lastFilterPillsSig = pillsSig;

        this.filterPillsTarget.hidden = false;
        this.filterPillsTarget.innerHTML = [
            `<button class="lmb-filter-pill ${this.activeFilter === 'all' ? 'is-active' : ''}" type="button" data-status-filter="all" aria-pressed="${this.activeFilter === 'all' ? 'true' : 'false'}">${this.escapeHtml(this.t('filter_all', 'Tümü'))}</button>`,
            ...defs.map((d) => `<button class="lmb-filter-pill ${this.activeFilter === d.key ? 'is-active' : ''}" type="button" data-status-filter="${this.escapeAttr(d.key)}" aria-pressed="${this.activeFilter === d.key ? 'true' : 'false'}">${this.escapeHtml(d.label)} <span class="lmb-badge-count">${d.count}</span></button>`),
        ].join('');

        this.filterPillsTarget.querySelectorAll('[data-status-filter]').forEach((btn) => {
            btn.addEventListener('click', () => {
                const next = btn.dataset.statusFilter;
                this.activeFilter = this.activeFilter === next ? 'all' : next;
                this.renderTree(false);
            });
        });
    }

    renderLocaleBar() {
        if (!this.hasLocaleBarTarget) {
            return;
        }
        if (!this.localeSummaries || this.localeSummaries.length < 2) {
            this.lastLocaleBarSig = null;
            this.localeBarTarget.hidden = true;
            this.localeBarTarget.innerHTML = '';
            return;
        }
        const currentLoc = this.getEffectiveLocaleKey();
        const currentCount = this.treeIndex ? this.treeIndex.byId.size : this.countNodes(this.items);
        const sig = JSON.stringify([
            currentLoc,
            currentCount,
            Boolean(this.hasDraftValue),
            this.localeSummaries.map((s) => `${String(s.locale || '')}|${typeof s.savedItemCount === 'number' ? s.savedItemCount : (Number(s.itemCount) || 0)}|${s.hasDraft ? 1 : 0}`),
        ]);
        if (this.lastLocaleBarSig === sig && this.localeBarTarget.innerHTML !== '') {
            return;
        }
        this.lastLocaleBarSig = sig;

        this.localeBarTarget.hidden = false;
        this.localeBarTarget.innerHTML = this.localeSummaries.map((s) => {
            const loc = String(s.locale || '');
            const isActive = loc === currentLoc;
            const displayCount = isActive
                ? currentCount
                : (typeof s.savedItemCount === 'number' ? s.savedItemCount : (Number(s.itemCount) || 0));
            const hasDraft = isActive ? this.hasDraftValue : Boolean(s.hasDraft);
            return `
                <button class="lmb-locale-tab ${isActive ? 'is-active' : ''}" type="button" data-switch-locale="${this.escapeAttr(loc)}" aria-pressed="${isActive ? 'true' : 'false'}">
                    ${this.svgIcon('globe', 12)}
                    <span>${this.escapeHtml(loc.toUpperCase())}</span>
                    <span class="lmb-badge-count">${displayCount}</span>
                    ${hasDraft ? `<span class="lmb-locale-draft-dot" title="${this.escapeAttr(this.t('draft_mode_badge', 'Taslak'))}" aria-hidden="true"></span>` : ''}
                </button>
            `;
        }).join('');

        this.localeBarTarget.querySelectorAll('[data-switch-locale]').forEach((btn) => {
            btn.addEventListener('click', () => {
                const targetLocale = btn.dataset.switchLocale;
                if (!targetLocale) {
                    return;
                }
                if (targetLocale === currentLoc) {
                    if (this.localeAbortController) {
                        this.localeAbortController.abort();
                        this.localeAbortController = null;
                    }
                    return;
                }
                this.switchLocale(targetLocale);
            });
        });
    }

    renderLocaleCopyBanner() {
        if (!this.hasLocaleCopyBannerTarget) {
            return;
        }
        if (this.items.length > 0 || !this.cloneUrlValue || !this.localeSummaries || this.localeSummaries.length < 2) {
            this.localeCopyBannerTarget.hidden = true;
            this.localeCopyBannerTarget.innerHTML = '';
            return;
        }
        const currentLoc = this.getEffectiveLocaleKey();
        const populated = this.localeSummaries.filter((s) => {
            const cnt = typeof s.savedItemCount === 'number' ? s.savedItemCount : (Number(s.itemCount) || 0);
            return String(s.locale || '') !== currentLoc && cnt > 0;
        });
        if (!populated.length) {
            this.localeCopyBannerTarget.hidden = true;
            this.localeCopyBannerTarget.innerHTML = '';
            return;
        }
        this.localeCopyBannerTarget.hidden = false;
        this.localeCopyBannerTarget.innerHTML = `
            <span class="lmb-notice-text">${this.svgIcon('copy', 14)} ${this.escapeHtml(this.t('locale_copy_prompt', 'Bu dil henüz boş. Şu dilden kopyalayabilirsiniz:'))}</span>
            <div class="lmb-toolbar-group">
                ${populated.map((s) => {
                    const loc = String(s.locale || '');
                    const cnt = typeof s.savedItemCount === 'number' ? s.savedItemCount : (Number(s.itemCount) || 0);
                    return `<button class="lmb-btn lmb-btn-sm lmb-btn-primary" type="button" data-copy-from-locale="${this.escapeAttr(loc)}">${this.escapeHtml(loc.toUpperCase())} (${cnt})</button>`;
                }).join('')}
            </div>
        `;
        this.localeCopyBannerTarget.querySelectorAll('[data-copy-from-locale]').forEach((btn) => {
            btn.addEventListener('click', () => {
                this.cloneFromMenu(this.codeValue, btn.dataset.copyFromLocale, btn);
            });
        });
    }

    async switchLocale(targetLocale) {
        if (!this.loadUrlTemplateValue || this.isSaving || this.isManagingMenu) {
            return;
        }
        this.flushPendingSync();
        if (this.dirty && !this.confirmAction(this.t('locale_switch_confirm', 'Kaydedilmemiş değişiklikler var. Dil değiştirilsin mi?'))) {
            return;
        }
        if (this.menuAbortController) {
            this.menuAbortController.abort();
            this.menuAbortController = null;
        }
        if (this.localeAbortController) {
            this.localeAbortController.abort();
        }
        this.abortPendingClone();
        const ctrl = new AbortController();
        this.localeAbortController = ctrl;
        const codeAtStart = this.codeValue;
        const seqAtStart = this.mutationSeq;

        this.closeMenuSwitcher();
        this.closeContextMenu();
        this.closeMoveModal();
        this.closeUtilityModal();
        this.cancelDrag();
        this.closeIconPickerState();

        const baseUrl = this.loadUrlTemplateValue.replace('__CODE__', encodeURIComponent(this.codeValue));
        const params = new URLSearchParams();
        params.set('locale', targetLocale);
        const localeKeys = (this.localeSummaries || []).map((s) => s.locale).filter(Boolean);
        if (localeKeys.length >= 2) {
            params.set('locales', localeKeys.join(','));
        }
        const sep = baseUrl.includes('?') ? '&' : '?';
        const safeSwitchLocaleUrl = this.resolveSameOriginApiUrl(`${baseUrl}${sep}${params.toString()}`);
        try {
            if (!safeSwitchLocaleUrl) {
                throw new Error('Blocked unsafe API URL');
            }
            const response = await fetch(safeSwitchLocaleUrl, {
                headers: { Accept: 'application/json', 'X-Requested-With': 'XMLHttpRequest' },
                signal: ctrl.signal,
            });
            if (!response.ok) {
                throw new Error('HTTP ' + response.status);
            }
            const data = await response.json();
            if (!this.element.isConnected || this.localeAbortController !== ctrl || this.codeValue !== codeAtStart || this.isSaving || this.isManagingMenu) {
                return;
            }
            if (this.mutationSeq !== seqAtStart && this.dirty && !this.confirmAction(this.t('locale_switch_confirm', 'Kaydedilmemiş değişiklikler var. Dil değiştirilsin mi?'))) {
                this.renderLocaleBar();
                return;
            }
            this.localeValue = targetLocale;
            this.versionValue = data.version || '';
            this.hasDraftValue = Boolean(data.hasDraft);
            if (typeof data.maxDepth === 'number' && data.maxDepth >= 1 && data.maxDepth <= 10) {
                this.maxDepthValue = data.maxDepth;
            }
            this.items = this.sanitizeImportedTree(Array.isArray(data.items) ? data.items : [], this.maxDepthValue, MAX_SERVER_NODES);
            this.brokenIds = new Set(Array.isArray(data.brokenIds) ? data.brokenIds.map(String) : []);
            this.staleLabels = data.staleLabels && typeof data.staleLabels === 'object' && !Array.isArray(data.staleLabels) ? data.staleLabels : {};
            this.ingestServerIconMeta(data);
            if (typeof data.name === 'string' && data.name.trim() !== '') {
                this.menuTitle = data.name.trim();
                if (this.hasMenuNameTarget) {
                    this.menuNameTarget.textContent = this.menuTitle;
                }
            }
            if (Array.isArray(data.availableMenus)) {
                this.availableMenus = data.availableMenus;
            }
            const loadedCount = this.countNodes(this.items);
            if (Array.isArray(data.locales) && data.locales.length >= 2) {
                this.localeSummaries = data.locales.map((s) => ({
                    ...s,
                    itemCount: Number(s.itemCount) || 0,
                    savedItemCount: Number(s.itemCount) || 0,
                    hasDraft: Boolean(s.hasDraft),
                }));
            } else {
                this.localeSummaries.forEach((s) => {
                    if (s.locale === targetLocale) {
                        s.savedItemCount = loadedCount;
                        s.itemCount = loadedCount;
                        s.hasDraft = this.hasDraftValue;
                    }
                });
            }
            this.clearHistoryStacks();
            this.cleanSnapshotJson = JSON.stringify(this.items);
            this.dirty = false;
            this.mutationSeq++;
            this.menuContextEpoch = (this.menuContextEpoch || 0) + 1;
            this.resetTransientUiState({ clearSearch: true, clearCollapsed: true });
            this.insertTarget = 'root:bottom';
            this.lastInsertTargetSig = null;
            this.checkLocalDraft();
            this.syncCurrentMenuInCatalog();
            this.syncDomValuesSnapshot(this.items, {
                brokenIds: Array.from(this.brokenIds),
                staleLabels: this.staleLabels,
            });
            this.renderTree(false);
            this.refreshLoadedSources();
            this.syncHiddenInput(false);
            this.syncBrowserEditorUrl();
            this.showToast(`${String(targetLocale).toUpperCase()} ${this.t('locale_loaded_toast', 'dili yüklendi')}`);
        } catch (err) {
            if (err?.name !== 'AbortError' && this.element.isConnected && this.localeAbortController === ctrl) {
                this.showToast(this.t('load_error', 'Yükleme başarısız oldu'));
            }
        } finally {
            if (this.localeAbortController === ctrl) {
                this.localeAbortController = null;
            }
        }
    }

    openCloneModal() {
        if (!this.hasUtilityModalTarget || !this.cloneUrlValue) {
            return;
        }
        this.flushPendingSync();
        const active = this.captureActiveTriggerEl();
        this.closeMenuSwitcher();
        this.closeContextMenu();
        this.closeMoveModal();
        this.lastModalTriggerEl = active;
        const currentLoc = this.getEffectiveLocaleKey();
        const menus = (this.availableMenus || []).filter((m) => !(m.code === this.codeValue && (m.locale || '') === currentLoc));
        this.utilityModalTarget.hidden = false;
        this.utilityModalTarget.innerHTML = `
            <div class="lmb-modal" role="dialog" aria-modal="true" aria-label="${this.escapeAttr(this.t('clone_modal_title', 'Başka Menüden Kopyala'))}">
                <div class="lmb-modal-header">
                    <div class="lmb-card-title">${this.svgIcon('copy', 15)} ${this.escapeHtml(this.t('clone_modal_title', 'Başka Menüden Kopyala'))}</div>
                    <button class="lmb-btn lmb-btn-icon lmb-btn-ghost" type="button" data-utility-close aria-label="${this.escapeAttr(this.t('cancel', 'Kapat'))}">${this.svgIcon('x', 15)}</button>
                </div>
                <div class="lmb-utility-body">
                    ${menus.length ? menus.map((m, idx) => `
                        <div class="lmb-move-target-row">
                            <div class="lmb-move-target-meta">
                                <span class="lmb-move-target-name">
                                    <strong>${this.escapeHtml(m.name || m.code)}</strong>
                                    <span class="lmb-badge-count">${this.escapeHtml(m.code)}</span>
                                    ${m.locale ? `<span class="lmb-badge lmb-badge-type">${this.escapeHtml(String(m.locale).toUpperCase())}</span>` : ''}
                                </span>
                                <span class="lmb-move-breadcrumb">${this.escapeHtml(String(Number(m.itemCount) || 0))} ${this.escapeHtml(this.t('items_unit', 'öğe'))}</span>
                            </div>
                            <button class="lmb-btn lmb-btn-sm lmb-btn-primary" type="button" data-clone-idx="${idx}">${this.svgIcon('copy', 12)} ${this.escapeHtml(this.t('clone_btn', 'Kopyala'))}</button>
                        </div>
                    `).join('') : `<div class="lmb-loading-box">${this.escapeHtml(this.t('clone_empty', 'Kopyalanabilecek başka kayıtlı menü bulunamadı'))}</div>`}
                </div>
            </div>
        `;
        this.bindUtilityModalChrome('clone');
        this.utilityModalTarget.querySelectorAll('[data-clone-idx]').forEach((btn) => {
            btn.addEventListener('click', () => {
                const chosen = menus[Number(btn.dataset.cloneIdx)];
                if (chosen) {
                    this.cloneFromMenu(chosen.code, chosen.locale || null, btn);
                }
            });
        });
    }

    /* ---------------- Multi-Menu Studio Bar: Switch, Create, Edit & Delete ---------------- */
    humanizeCode(code) {
        const raw = String(code || '').replace(/[-_]+/g, ' ').trim();
        return raw ? raw.charAt(0).toUpperCase() + raw.slice(1) : 'Menu';
    }

    slugifyMenuCode(input) {
        const trMap = {
            ç: 'c', ğ: 'g', ı: 'i', ö: 'o', ş: 's', ü: 'u',
            Ç: 'c', Ğ: 'g', İ: 'i', I: 'i', Ö: 'o', Ş: 's', Ü: 'u',
        };
        const mapped = String(input || '').replace(/[çğıöşüÇĞİIÖŞÜ]/g, (ch) => trMap[ch] || ch);
        const slug = mapped
            .toLowerCase()
            .replace(/[^a-z0-9_-]+/g, '_')
            .replace(/^[_-]+|[_-]+$/g, '')
            .replace(/[_-]{2,}/g, '_')
            .slice(0, 64);
        if (/^(?:CON|PRN|AUX|NUL|COM[1-9]|LPT[1-9])$/i.test(slug)) {
            return `${slug}_menu`;
        }
        return slug;
    }

    syncCurrentMenuInCatalog(itemCountOverride = null) {
        if (!Array.isArray(this.availableMenus)) {
            this.availableMenus = [];
        }
        const currentLoc = this.localeValue || null;
        const currentCount = typeof itemCountOverride === 'number' ? itemCountOverride : this.countNodes(this.items);
        const existingIdx = this.availableMenus.findIndex(
            (m) => m && m.code === this.codeValue && (m.locale || null) === currentLoc,
        );
        const entry = {
            code: this.codeValue,
            name: this.menuTitle || this.humanizeCode(this.codeValue),
            locale: currentLoc,
            maxDepth: this.maxDepthValue,
            itemCount: currentCount,
            hasDraft: Boolean(this.hasDraftValue),
        };
        if (existingIdx >= 0) {
            this.availableMenus[existingIdx] = entry;
        } else {
            this.availableMenus.push(entry);
        }
    }

    getGroupedMenus() {
        const currentLoc = this.getEffectiveLocaleKey();
        const byCode = new Map();
        (this.availableMenus || []).forEach((m) => {
            if (!m || typeof m.code !== 'string' || m.code === '') {
                return;
            }
            const existing = byCode.get(m.code);
            const loc = m.locale || '';
            const priority = loc === currentLoc ? 3 : (loc === '' ? 2 : 1);
            if (!existing || priority > existing.priority) {
                byCode.set(m.code, {
                    priority,
                    code: m.code,
                    name: m.name || this.humanizeCode(m.code),
                    locale: m.locale || null,
                    maxDepth: Number(m.maxDepth) || 4,
                    itemCount: Number(m.itemCount) || 0,
                    hasDraft: Boolean(m.hasDraft),
                });
            }
        });
        const liveCount = this.treeIndex ? this.treeIndex.byId.size : this.countNodes(this.items);
        byCode.set(this.codeValue, {
            priority: 4,
            code: this.codeValue,
            name: this.menuTitle || this.humanizeCode(this.codeValue),
            locale: this.localeValue || null,
            maxDepth: this.maxDepthValue,
            itemCount: liveCount,
            hasDraft: Boolean(this.hasDraftValue),
        });
        return Array.from(byCode.values()).sort((a, b) => {
            if (a.code === 'main') {
                return -1;
            }
            if (b.code === 'main') {
                return 1;
            }
            return a.name.localeCompare(b.name, undefined, { numeric: true, sensitivity: 'base' });
        });
    }

    computeMenuBarSig(uid, activeEntry, grouped) {
        return JSON.stringify([
            uid,
            this.codeValue,
            activeEntry.name,
            activeEntry.itemCount,
            Boolean(activeEntry.hasDraft),
            Boolean(this.menuSwitcherOpen),
            String(this.menuSwitcherQuery || ''),
            Number(this.menuSwitcherHighlightIdx) || 0,
            this.updateMenuUrlValue || '',
            this.createMenuUrlValue || '',
            grouped.map((m) => `${m.code}|${m.name}|${m.itemCount}|${m.hasDraft ? 1 : 0}`),
        ]);
    }

    closeMenuSwitcher(restoreFocus = false) {
        if (!this.menuSwitcherOpen) {
            return;
        }
        this.menuSwitcherOpen = false;
        this.menuSwitcherQuery = '';
        this.menuSwitcherHighlightIdx = 0;
        if (!this.hasMenuBarTarget) {
            this.lastMenuBarSig = null;
            return;
        }
        const btn = this.menuBarTarget.querySelector('[data-toggle-menu-switcher]');
        const popover = this.menuBarTarget.querySelector('[data-menu-popover]');
        const searchInput = this.menuBarTarget.querySelector('[data-menu-switcher-search]');
        if (btn) {
            btn.classList.remove('is-open');
            btn.setAttribute('aria-expanded', 'false');
        }
        if (searchInput) {
            searchInput.value = '';
            searchInput.setAttribute('aria-expanded', 'false');
            searchInput.removeAttribute('aria-activedescendant');
        }
        if (popover) {
            popover.hidden = true;
        }
        const grouped = this.getGroupedMenus();
        const activeEntry = grouped.find((m) => m.code === this.codeValue) || {
            code: this.codeValue,
            name: this.menuTitle || this.humanizeCode(this.codeValue),
            itemCount: this.treeIndex ? this.treeIndex.byId.size : this.countNodes(this.items),
            hasDraft: Boolean(this.hasDraftValue),
        };
        this.lastMenuBarSig = this.computeMenuBarSig(this.instanceUid || 'i0', activeEntry, grouped);
        if (restoreFocus && btn) {
            btn.focus();
        }
    }

    getFilteredMenusForSwitcher(grouped = null) {
        const list = grouped || this.getGroupedMenus();
        const q = String(this.menuSwitcherQuery || '').trim().toLowerCase();
        if (!q) {
            return list;
        }
        return list.filter((m) => (m.name || '').toLowerCase().includes(q) || (m.code || '').toLowerCase().includes(q));
    }

    renderMenuSwitcherListHTML(grouped = null) {
        const filtered = this.getFilteredMenusForSwitcher(grouped);
        if (!filtered.length) {
            return `<div class="lmb-loading-box">${this.escapeHtml(this.t('no_results', 'Sonuç bulunamadı'))}</div>`;
        }
        const maxRendered = 120;
        const visible = filtered.slice(0, maxRendered);
        const safeHighlight = Math.min(visible.length - 1, Math.max(0, Number(this.menuSwitcherHighlightIdx) || 0));
        this.menuSwitcherHighlightIdx = safeHighlight;
        const optPrefix = `${this.instanceUid || 'i0'}-${String(this.codeValue || 'menu').replace(/[^a-zA-Z0-9_-]/g, '_')}`;

        const rowsHtml = visible.map((m, idx) => {
            const isActive = m.code === this.codeValue;
            const isHighlighted = idx === safeHighlight;
            return `
                <button
                    id="lmb-menu-opt-${optPrefix}-${idx}"
                    class="lmb-menu-option ${isActive ? 'is-active' : ''} ${isHighlighted ? 'is-highlighted' : ''}"
                    type="button"
                    role="option"
                    tabindex="-1"
                    aria-selected="${isActive ? 'true' : 'false'}"
                    data-switch-menu="${this.escapeAttr(m.code)}"
                >
                    <span class="lmb-menu-option-check" aria-hidden="true">${isActive ? this.svgIcon('check', 13) : ''}</span>
                    <span class="lmb-menu-option-name">${this.escapeHtml(m.name)}</span>
                    <code class="lmb-menu-code-pill">${this.escapeHtml(m.code)}</code>
                    <span class="lmb-badge-count">${m.itemCount}</span>
                    ${m.hasDraft ? `<span class="lmb-locale-draft-dot" title="${this.escapeAttr(this.t('draft_mode_badge', 'Taslak'))}" aria-hidden="true"></span>` : ''}
                </button>
            `;
        }).join('');

        const overflowHtml = filtered.length > maxRendered
            ? `<div class="lmb-menu-popover-more">+${filtered.length - maxRendered} ${this.escapeHtml(this.t('menu_search_more', 'menü daha — aramayı daraltın'))}</div>`
            : '';

        return rowsHtml + overflowHtml;
    }

    bindMenuSwitcherOptionClicks(container) {
        if (!container) {
            return;
        }
        container.querySelectorAll('[data-switch-menu]').forEach((btn) => {
            btn.addEventListener('click', (e) => {
                e.stopPropagation();
                const targetCode = btn.dataset.switchMenu;
                this.closeMenuSwitcher(true);
                this.switchMenu(targetCode, { restoreSwitcherFocus: true });
            });
        });
    }

    renderMenuBar() {
        if (this.hasMenuCodeBadgeTarget) {
            this.menuCodeBadgeTarget.textContent = this.codeValue;
        }
        if (this.hasMenuNameTarget) {
            this.menuNameTarget.textContent = this.menuTitle || this.humanizeCode(this.codeValue);
        }
        const effectiveLabel = this.menuTitle || this.codeValue;
        this.element.setAttribute?.('aria-label', effectiveLabel);
        this.element.querySelector?.('.lmb-tree-panel')?.setAttribute('aria-label', effectiveLabel);

        if (!this.hasMenuBarTarget) {
            return;
        }
        if (!this.menuManagementEnabledValue) {
            this.lastMenuBarSig = null;
            this.menuBarTarget.hidden = true;
            this.menuBarTarget.innerHTML = '';
            return;
        }

        const grouped = this.getGroupedMenus();
        const activeEntry = grouped.find((m) => m.code === this.codeValue) || {
            code: this.codeValue,
            name: this.menuTitle || this.humanizeCode(this.codeValue),
            itemCount: this.treeIndex ? this.treeIndex.byId.size : this.countNodes(this.items),
            hasDraft: Boolean(this.hasDraftValue),
        };

        const uid = this.instanceUid || 'i0';
        const sig = this.computeMenuBarSig(uid, activeEntry, grouped);
        if (this.lastMenuBarSig === sig && this.menuBarTarget.innerHTML !== '') {
            return;
        }
        this.lastMenuBarSig = sig;

        const listboxId = `lmb-menu-listbox-${uid}-${String(this.codeValue || 'menu').replace(/[^a-zA-Z0-9_-]/g, '_')}`;

        this.menuBarTarget.hidden = false;
        this.menuBarTarget.innerHTML = `
            <div class="lmb-menu-bar-left">
                <span class="lmb-menu-bar-label">
                    ${this.escapeHtml(this.t('menus_label', 'Menüler'))}
                    <span class="lmb-badge-count" aria-label="${this.escapeAttr(`${grouped.length} ${this.t('menus_count_unit', 'menü')}`)}">${grouped.length}</span>
                </span>
                <div class="lmb-menu-switcher" data-menu-switcher>
                    <button
                        class="lmb-menu-switcher-btn ${this.menuSwitcherOpen ? 'is-open' : ''}"
                        type="button"
                        data-toggle-menu-switcher
                        aria-haspopup="listbox"
                        aria-expanded="${this.menuSwitcherOpen ? 'true' : 'false'}"
                        aria-controls="${this.escapeAttr(listboxId)}"
                        title="${this.escapeAttr(`${activeEntry.name} (${activeEntry.code})`)}"
                    >
                        <span class="lmb-menu-switcher-name">${this.escapeHtml(activeEntry.name)}</span>
                        <code class="lmb-menu-code-pill">${this.escapeHtml(activeEntry.code)}</code>
                        <span class="lmb-badge-count">${activeEntry.itemCount}</span>
                        ${activeEntry.hasDraft ? `<span class="lmb-locale-draft-dot" title="${this.escapeAttr(this.t('draft_mode_badge', 'Taslak'))}" aria-hidden="true"></span>` : ''}
                        <span class="lmb-menu-switcher-chevron" aria-hidden="true">${this.svgIcon('chevron-down', 14)}</span>
                    </button>
                    <div class="lmb-menu-popover" data-menu-popover ${this.menuSwitcherOpen ? '' : 'hidden'}>
                        <div class="lmb-menu-popover-search">
                            <input
                                class="lmb-input"
                                type="search"
                                role="combobox"
                                aria-autocomplete="list"
                                aria-expanded="${this.menuSwitcherOpen ? 'true' : 'false'}"
                                aria-controls="${this.escapeAttr(listboxId)}"
                                data-menu-switcher-search
                                aria-label="${this.escapeAttr(this.t('menu_search_placeholder', 'Menü adı veya kodu ara...'))}"
                                placeholder="${this.escapeAttr(this.t('menu_search_placeholder', 'Menü adı veya kodu ara...'))}"
                                value="${this.escapeAttr(this.menuSwitcherQuery)}"
                            />
                        </div>
                        <div id="${this.escapeAttr(listboxId)}" class="lmb-menu-popover-list" role="listbox" aria-label="${this.escapeAttr(this.t('menus_label', 'Menüler'))}" data-menu-popover-list>
                            ${this.renderMenuSwitcherListHTML(grouped)}
                        </div>
                    </div>
                </div>
            </div>
            <div class="lmb-menu-bar-actions">
                ${this.updateMenuUrlValue ? `<button class="lmb-btn lmb-btn-sm" type="button" data-open-edit-menu>${this.svgIcon('pencil', 13)} <span>${this.escapeHtml(this.t('edit_menu_btn', 'Menüyü Düzenle'))}</span></button>` : ''}
                ${this.createMenuUrlValue ? `<button class="lmb-btn lmb-btn-sm lmb-btn-primary" type="button" data-open-create-menu>${this.svgIcon('plus', 13)} <span>${this.escapeHtml(this.t('new_menu_btn', 'Yeni Menü'))}</span></button>` : ''}
            </div>
        `;

        const switcherEl = this.menuBarTarget.querySelector('[data-menu-switcher]');
        const switcherBtn = this.menuBarTarget.querySelector('[data-toggle-menu-switcher]');
        const popover = this.menuBarTarget.querySelector('[data-menu-popover]');
        const searchInput = this.menuBarTarget.querySelector('[data-menu-switcher-search]');
        const listEl = this.menuBarTarget.querySelector('[data-menu-popover-list]');
        const syncActiveDescendant = () => {
            if (!searchInput || !listEl) {
                return;
            }
            const opts = Array.from(listEl.querySelectorAll('[data-switch-menu]'));
            const clamped = opts.length ? Math.min(opts.length - 1, Math.max(0, Number(this.menuSwitcherHighlightIdx) || 0)) : -1;
            if (clamped >= 0 && opts[clamped]?.id) {
                searchInput.setAttribute('aria-activedescendant', opts[clamped].id);
            } else {
                searchInput.removeAttribute('aria-activedescendant');
            }
        };
        if (this.menuSwitcherOpen) {
            syncActiveDescendant();
        }
        switcherEl?.addEventListener('focusout', (e) => {
            if (!this.menuSwitcherOpen) {
                return;
            }
            const nextTarget = e.relatedTarget;
            if (nextTarget && !switcherEl.contains(nextTarget)) {
                this.closeMenuSwitcher();
            }
        });

        switcherBtn?.addEventListener('click', (e) => {
            e.stopPropagation();
            this.closeContextMenu();
            if (this.menuSwitcherOpen) {
                this.closeMenuSwitcher();
                return;
            }
            this.menuSwitcherOpen = true;
            this.menuSwitcherQuery = '';
            this.menuSwitcherHighlightIdx = Math.max(0, grouped.findIndex((m) => m.code === this.codeValue));
            switcherBtn.classList.add('is-open');
            switcherBtn.setAttribute('aria-expanded', 'true');
            if (popover) {
                popover.hidden = false;
            }
            if (searchInput) {
                searchInput.value = '';
                searchInput.setAttribute('aria-expanded', 'true');
            }
            if (listEl) {
                listEl.innerHTML = this.renderMenuSwitcherListHTML(grouped);
                this.bindMenuSwitcherOptionClicks(listEl);
            }
            syncActiveDescendant();
            this.lastMenuBarSig = this.computeMenuBarSig(uid, activeEntry, grouped);
            this.scheduleFocus(() => searchInput?.focus());
        });

        searchInput?.addEventListener('input', () => {
            this.menuSwitcherQuery = searchInput.value || '';
            this.menuSwitcherHighlightIdx = 0;
            if (listEl) {
                listEl.innerHTML = this.renderMenuSwitcherListHTML();
                this.bindMenuSwitcherOptionClicks(listEl);
            }
            syncActiveDescendant();
            this.lastMenuBarSig = this.computeMenuBarSig(uid, activeEntry, grouped);
        });

        searchInput?.addEventListener('keydown', (e) => {
            if (e.key === 'Escape') {
                e.preventDefault();
                e.stopPropagation();
                this.closeMenuSwitcher(true);
                return;
            }
            const opts = listEl ? Array.from(listEl.querySelectorAll('[data-switch-menu]')) : [];
            if (!opts.length) {
                return;
            }
            const currentIdx = Math.min(opts.length - 1, Math.max(0, Number(this.menuSwitcherHighlightIdx) || 0));
            if (e.key === 'ArrowDown') {
                e.preventDefault();
                this.menuSwitcherHighlightIdx = (currentIdx + 1) % opts.length;
                opts.forEach((opt, i) => opt.classList.toggle('is-highlighted', i === this.menuSwitcherHighlightIdx));
                opts[this.menuSwitcherHighlightIdx]?.scrollIntoView?.({ block: 'nearest' });
                syncActiveDescendant();
                this.lastMenuBarSig = this.computeMenuBarSig(uid, activeEntry, grouped);
            } else if (e.key === 'ArrowUp') {
                e.preventDefault();
                this.menuSwitcherHighlightIdx = (currentIdx - 1 + opts.length) % opts.length;
                opts.forEach((opt, i) => opt.classList.toggle('is-highlighted', i === this.menuSwitcherHighlightIdx));
                opts[this.menuSwitcherHighlightIdx]?.scrollIntoView?.({ block: 'nearest' });
                syncActiveDescendant();
                this.lastMenuBarSig = this.computeMenuBarSig(uid, activeEntry, grouped);
            } else if (e.key === 'Enter') {
                e.preventDefault();
                const pickedBtn = opts[currentIdx];
                const targetCode = pickedBtn?.dataset?.switchMenu;
                if (targetCode) {
                    this.closeMenuSwitcher(true);
                    this.switchMenu(targetCode, { restoreSwitcherFocus: true });
                }
            }
        });

        this.bindMenuSwitcherOptionClicks(listEl);
        this.menuBarTarget.querySelector('[data-open-edit-menu]')?.addEventListener('click', () => {
            this.closeMenuSwitcher();
            this.openEditMenuModal();
        });
        this.menuBarTarget.querySelector('[data-open-create-menu]')?.addEventListener('click', () => {
            this.closeMenuSwitcher();
            this.openCreateMenuModal();
        });
    }

    syncBrowserEditorUrl() {
        if (this.revisionsUrlTemplateValue) {
            let nextRev = this.revisionsUrlTemplateValue.replace('__CODE__', encodeURIComponent(this.codeValue));
            if (this.localeValue) {
                const sep = nextRev.includes('?') ? '&' : '?';
                nextRev += `${sep}locale=${encodeURIComponent(this.localeValue)}`;
            }
            this.revisionsUrlValue = nextRev;
        }
        if (
            this.editorUrlTemplateValue
            && this.editorUrlTemplateValue.includes('__CODE__')
            && typeof window !== 'undefined'
            && typeof window.history?.replaceState === 'function'
        ) {
            try {
                const candidate = this.editorUrlTemplateValue.replace('__CODE__', encodeURIComponent(this.codeValue));
                const urlObj = new URL(candidate, window.location.origin);
                if (urlObj.origin === window.location.origin) {
                    window.history.replaceState(window.history.state, '', urlObj.pathname + urlObj.search + urlObj.hash);
                }
            } catch {
                // Ignore invalid URL templates.
            }
        }
    }

    applyLoadedMenuPayload(data, fallbackCode) {
        const nextCode = typeof data.code === 'string' && data.code.trim() !== '' ? data.code.trim() : fallbackCode;
        this.codeValue = nextCode;
        this.menuTitle = typeof data.name === 'string' && data.name.trim() !== ''
            ? data.name.trim()
            : this.humanizeCode(nextCode);
        if (data.locale !== undefined) {
            this.localeValue = typeof data.locale === 'string' ? data.locale : '';
        }
        this.versionValue = typeof data.version === 'string' ? data.version : '';
        this.hasDraftValue = Boolean(data.hasDraft);
        if (typeof data.maxDepth === 'number' && data.maxDepth >= 1 && data.maxDepth <= 10) {
            this.maxDepthValue = data.maxDepth;
        }
        this.items = this.sanitizeImportedTree(Array.isArray(data.items) ? data.items : [], this.maxDepthValue, MAX_SERVER_NODES);
        this.brokenIds = new Set(Array.isArray(data.brokenIds) ? data.brokenIds.map(String) : []);
        this.staleLabels = data.staleLabels && typeof data.staleLabels === 'object' && !Array.isArray(data.staleLabels)
            ? data.staleLabels
            : {};
        this.ingestServerIconMeta(data);
        if (Array.isArray(data.availableMenus)) {
            this.availableMenus = data.availableMenus;
        }
        if (Array.isArray(data.locales) && data.locales.length >= 2) {
            this.localeSummaries = data.locales.map((s) => ({
                ...s,
                itemCount: Number(s.itemCount) || 0,
                savedItemCount: Number(s.itemCount) || 0,
                hasDraft: Boolean(s.hasDraft),
            }));
        } else if (Array.isArray(this.localeSummaries) && this.localeSummaries.length >= 2) {
            const currentLoc = this.getEffectiveLocaleKey();
            const loadedCount = this.countNodes(this.items);
            this.localeSummaries.forEach((s) => {
                if (s.locale === currentLoc) {
                    s.savedItemCount = loadedCount;
                    s.itemCount = loadedCount;
                    s.hasDraft = this.hasDraftValue;
                } else {
                    const match = (this.availableMenus || []).find((m) => m.code === nextCode && (m.locale || '') === s.locale);
                    s.savedItemCount = match ? (Number(match.itemCount) || 0) : 0;
                    s.itemCount = s.savedItemCount;
                    s.hasDraft = match ? Boolean(match.hasDraft) : false;
                }
            });
        }
        this.clearHistoryStacks();
        this.cleanSnapshotJson = JSON.stringify(this.items);
        this.dirty = false;
        this.mutationSeq++;
        this.menuContextEpoch = (this.menuContextEpoch || 0) + 1;
        this.resetTransientUiState({ clearSearch: true, clearCollapsed: true });
        this.insertTarget = 'root:bottom';
        this.lastInsertTargetSig = null;
        this.checkLocalDraft();
        this.syncCurrentMenuInCatalog();
        this.syncDomValuesSnapshot(this.items);
        this.renderTree(false);
        this.refreshLoadedSources();
        this.syncHiddenInput(false);
        this.syncBrowserEditorUrl();
    }

    syncIconValuesSnapshot(itemLists = [this.items]) {
        this.lockedIconsValue = Array.from(this.lockedIcons || []);
        if (!(this.svgCache instanceof Map) || this.svgCache.size === 0) {
            this.iconSvgsValue = {};
            return;
        }
        const usedIcons = new Set();
        const collectIcons = (list) => {
            if (!Array.isArray(list)) {
                return;
            }
            for (const node of list) {
                if (node && typeof node === 'object') {
                    if (typeof node.icon === 'string' && node.icon.trim() !== '') {
                        usedIcons.add(node.icon.trim());
                    }
                    if (Array.isArray(node.children)) {
                        collectIcons(node.children);
                    }
                }
            }
        };
        itemLists.forEach((list) => collectIcons(list));
        const iconSvgs = {};
        usedIcons.forEach((iconName) => {
            if (this.svgCache.has(iconName)) {
                iconSvgs[iconName] = this.svgCache.get(iconName);
            }
        });
        this.iconSvgsValue = iconSvgs;
    }

    syncDomValuesSnapshot(itemsSnapshot = null, healthOverride = null) {
        if (Array.isArray(itemsSnapshot)) {
            this.serverSnapshotItems = structuredClone(itemsSnapshot);
            this.serverSnapshotBrokenIds = Array.isArray(healthOverride?.brokenIds)
                ? healthOverride.brokenIds.map(String)
                : Array.from(this.brokenIds || []);
            this.serverSnapshotStaleLabels = healthOverride?.staleLabels && typeof healthOverride.staleLabels === 'object' && !Array.isArray(healthOverride.staleLabels)
                ? { ...healthOverride.staleLabels }
                : (this.staleLabels && typeof this.staleLabels === 'object' ? { ...this.staleLabels } : {});
        }
        const snapshotItems = Array.isArray(this.serverSnapshotItems) ? this.serverSnapshotItems : this.items;
        this.itemsValue = snapshotItems;
        this.menuTitleValue = this.menuTitle || '';
        this.availableMenusValue = Array.isArray(this.availableMenus) ? this.availableMenus : [];
        this.localesValue = Array.isArray(this.localeSummaries)
            ? this.localeSummaries.map((s) => ({
                locale: s.locale,
                itemCount: Number(s.savedItemCount ?? s.itemCount) || 0,
                hasDraft: Boolean(s.hasDraft),
            }))
            : [];
        this.brokenIdsValue = Array.isArray(this.serverSnapshotBrokenIds)
            ? [...this.serverSnapshotBrokenIds]
            : Array.from(this.brokenIds || []);
        this.staleLabelsValue = this.serverSnapshotStaleLabels && typeof this.serverSnapshotStaleLabels === 'object'
            ? { ...this.serverSnapshotStaleLabels }
            : {};
        this.syncIconValuesSnapshot([snapshotItems, this.items]);
    }

    abortPendingClone() {
        if (this.cloneAbortController) {
            this.cloneAbortController.abort();
            this.cloneAbortController = null;
        }
    }

    async switchMenu(targetCode, { skipConfirm = false, allowDuringManage = false, restoreSwitcherFocus = false } = {}) {
        const cleanCode = String(targetCode || '').trim();
        if (!cleanCode) {
            return;
        }
        if (cleanCode === this.codeValue) {
            if (this.menuAbortController) {
                this.menuAbortController.abort();
                this.menuAbortController = null;
            }
            return;
        }
        if (!this.loadUrlTemplateValue || this.isSaving || (!allowDuringManage && this.isManagingMenu)) {
            return false;
        }
        if (!skipConfirm) {
            this.flushPendingSync();
        } else {
            clearTimeout(this.draftSyncTimer);
            this.draftSyncTimer = null;
        }
        if (!skipConfirm && this.dirty && !this.confirmAction(this.t('menu_switch_confirm', 'Kaydedilmemiş değişiklikler var. Başka menüye geçilsin mi?'))) {
            this.renderMenuBar();
            if (restoreSwitcherFocus && this.hasMenuBarTarget) {
                this.scheduleFocus(() => {
                    this.menuBarTarget.querySelector('[data-toggle-menu-switcher]')?.focus();
                });
            }
            return;
        }
        if (this.localeAbortController) {
            this.localeAbortController.abort();
            this.localeAbortController = null;
        }
        if (this.menuAbortController) {
            this.menuAbortController.abort();
        }
        this.abortPendingClone();
        const ctrl = new AbortController();
        this.menuAbortController = ctrl;
        const seqAtStart = this.mutationSeq;

        this.closeMenuSwitcher();
        this.closeContextMenu();
        this.closeMoveModal();
        this.closeUtilityModal();
        this.cancelDrag();
        this.closeIconPickerState();

        const baseUrl = this.loadUrlTemplateValue.replace('__CODE__', encodeURIComponent(cleanCode));
        const params = new URLSearchParams();
        if (this.localeValue) {
            params.set('locale', this.localeValue);
        }
        const localeKeys = (this.localeSummaries || []).map((s) => s.locale).filter(Boolean);
        if (localeKeys.length >= 2) {
            params.set('locales', localeKeys.join(','));
        }
        const qs = params.toString();
        const sep = baseUrl.includes('?') ? '&' : '?';
        const requestUrl = this.resolveSameOriginApiUrl(qs ? `${baseUrl}${sep}${qs}` : baseUrl);

        try {
            if (!requestUrl) {
                throw new Error('Blocked unsafe API URL');
            }
            const response = await fetch(requestUrl, {
                headers: { Accept: 'application/json', 'X-Requested-With': 'XMLHttpRequest' },
                signal: ctrl.signal,
            });
            if (!response.ok) {
                throw new Error('HTTP ' + response.status);
            }
            const data = await response.json();
            if (!this.element.isConnected || this.menuAbortController !== ctrl || this.isSaving || (!allowDuringManage && this.isManagingMenu)) {
                return false;
            }
            if (!skipConfirm && this.mutationSeq !== seqAtStart && this.dirty && !this.confirmAction(this.t('menu_switch_confirm', 'Kaydedilmemiş değişiklikler var. Başka menüye geçilsin mi?'))) {
                this.renderMenuBar();
                if (restoreSwitcherFocus && this.hasMenuBarTarget) {
                    this.scheduleFocus(() => {
                        this.menuBarTarget.querySelector('[data-toggle-menu-switcher]')?.focus();
                    });
                }
                return false;
            }
            this.applyLoadedMenuPayload(data, cleanCode);
            if (restoreSwitcherFocus && this.hasMenuBarTarget) {
                this.scheduleFocus(() => {
                    this.menuBarTarget.querySelector('[data-toggle-menu-switcher]')?.focus();
                });
            }
            this.showToast(`"${this.menuTitle}" ${this.t('menu_switched_toast', 'menüsü yüklendi')}`);
            return true;
        } catch (err) {
            if (err?.name !== 'AbortError' && this.element.isConnected && this.menuAbortController === ctrl) {
                this.showToast(this.t('load_error', 'Yükleme başarısız oldu'));
                if (restoreSwitcherFocus && this.hasMenuBarTarget) {
                    this.scheduleFocus(() => {
                        this.menuBarTarget.querySelector('[data-toggle-menu-switcher]')?.focus();
                    });
                }
            }
            return false;
        } finally {
            if (this.menuAbortController === ctrl) {
                this.menuAbortController = null;
            }
        }
    }

    openCreateMenuModal() {
        if (!this.hasUtilityModalTarget || !this.createMenuUrlValue || this.isSaving || this.isManagingMenu) {
            return;
        }
        this.flushPendingSync();
        const active = this.captureActiveTriggerEl();
        this.closeMenuSwitcher();
        this.closeContextMenu();
        this.closeMoveModal();
        this.lastModalTriggerEl = active;
        const maxCeiling = Math.min(10, Math.max(1, Number(this.configuredMaxDepthValue) || this.maxDepthValue || 4));
        const defaultDepth = Math.min(maxCeiling, Math.max(1, Number(this.maxDepthValue) || maxCeiling));
        const depthOptions = Array.from({ length: maxCeiling }, (_, i) => i + 1);
        const grouped = this.getGroupedMenus();
        const uid = this.instanceUid || 'i0';

        this.utilityModalTarget.hidden = false;
        this.utilityModalTarget.innerHTML = `
            <div class="lmb-modal" role="dialog" aria-modal="true" aria-label="${this.escapeAttr(this.t('new_menu_modal_title', 'Yeni Menü Oluştur'))}">
                <div class="lmb-modal-header">
                    <div class="lmb-card-title">${this.svgIcon('plus', 15)} ${this.escapeHtml(this.t('new_menu_modal_title', 'Yeni Menü Oluştur'))}</div>
                    <button class="lmb-btn lmb-btn-icon lmb-btn-ghost" type="button" data-utility-close aria-label="${this.escapeAttr(this.t('cancel', 'Kapat'))}">${this.svgIcon('x', 15)}</button>
                </div>
                <div class="lmb-utility-body">
                    <div class="lmb-modal-form">
                        <div>
                            <label class="lmb-label" for="lmb-create-menu-name-${uid}">${this.escapeHtml(this.t('field_menu_name', 'Menü Başlığı'))}</label>
                            <input id="lmb-create-menu-name-${uid}" class="lmb-input" type="text" maxlength="180" data-create-name placeholder="${this.escapeAttr(this.t('placeholder_menu_name', 'Örn: Kurumsal Footer, Üst Bar'))}" />
                        </div>
                        <div class="lmb-editor-grid">
                            <div>
                                <label class="lmb-label" for="lmb-create-menu-code-${uid}">${this.escapeHtml(this.t('field_menu_code', 'Menü Kodu (Slug)'))}</label>
                                <input id="lmb-create-menu-code-${uid}" class="lmb-input" type="text" maxlength="64" data-create-code placeholder="${this.escapeAttr(this.t('placeholder_menu_code', 'kurumsal_footer'))}" />
                                <div class="lmb-field-hint">${this.escapeHtml(this.t('menu_code_hint', 'Harf, rakam, tire (-) ve alt çizgi (_) kullanılabilir'))}</div>
                            </div>
                            <div>
                                <label class="lmb-label" for="lmb-create-menu-depth-${uid}">${this.escapeHtml(this.t('field_max_depth', 'Maksimum Ağaç Derinliği'))}</label>
                                <select id="lmb-create-menu-depth-${uid}" class="lmb-select" data-create-depth>
                                    ${depthOptions.map((d) => `<option value="${d}" ${d === defaultDepth ? 'selected' : ''}>${d} ${this.escapeHtml(this.t('level', 'Seviye'))}</option>`).join('')}
                                </select>
                            </div>
                        </div>
                        <div>
                            <label class="lmb-label" for="lmb-create-menu-from-${uid}">${this.escapeHtml(this.t('field_start_from', 'Başlangıç İçeriği'))}</label>
                            <select id="lmb-create-menu-from-${uid}" class="lmb-select" data-create-from>
                                <option value="" data-from-depth="0">${this.escapeHtml(this.t('start_empty_menu', 'Boş menü olarak başlat'))}</option>
                                ${grouped.map((m) => `
                                    <option value="${this.escapeAttr(m.code)}" data-from-locale="${this.escapeAttr(m.locale || '')}" data-from-depth="${this.escapeAttr(String(m.maxDepth || 4))}">
                                        ${this.escapeHtml(`${m.name} (${m.code}) — ${m.itemCount} ${this.t('items_unit', 'öğe')}`)}
                                    </option>
                                `).join('')}
                            </select>
                        </div>
                        <div class="lmb-notice-banner lmb-notice-warning" role="alert" data-menu-form-error hidden></div>
                        <div class="lmb-modal-actions">
                            <button class="lmb-btn lmb-btn-sm lmb-btn-ghost" type="button" data-utility-close>${this.escapeHtml(this.t('cancel', 'İptal'))}</button>
                            <button class="lmb-btn lmb-btn-sm lmb-btn-primary" type="button" data-create-submit>${this.svgIcon('plus', 13)} ${this.escapeHtml(this.t('create_menu_submit', 'Menüyü Oluştur'))}</button>
                        </div>
                    </div>
                </div>
            </div>
        `;
        this.bindUtilityModalChrome('create');

        const nameInput = this.utilityModalTarget.querySelector('[data-create-name]');
        const codeInput = this.utilityModalTarget.querySelector('[data-create-code]');
        const depthSelect = this.utilityModalTarget.querySelector('[data-create-depth]');
        const fromSelect = this.utilityModalTarget.querySelector('[data-create-from]');
        const errorBox = this.utilityModalTarget.querySelector('[data-menu-form-error]');
        const submitBtn = this.utilityModalTarget.querySelector('[data-create-submit]');
        let codeTouched = false;

        nameInput?.addEventListener('input', () => {
            if (!codeTouched && codeInput) {
                codeInput.value = this.slugifyMenuCode(nameInput.value);
            }
        });
        codeInput?.addEventListener('input', () => {
            codeTouched = codeInput.value.trim() !== '';
        });
        fromSelect?.addEventListener('change', () => {
            const opt = fromSelect.selectedOptions?.[0];
            const templateDepth = Number(opt?.dataset?.fromDepth) || 0;
            if (depthSelect && templateDepth > 0) {
                const nextDepth = Math.min(maxCeiling, Math.max(Number(depthSelect.value) || 1, templateDepth));
                depthSelect.value = String(nextDepth);
            }
        });

        const triggerSubmit = () => {
            const selectedOpt = fromSelect?.selectedOptions?.[0];
            this.submitCreateMenu({
                name: nameInput?.value || '',
                code: codeInput?.value || '',
                maxDepth: Number(depthSelect?.value) || defaultDepth,
                fromCode: fromSelect?.value || null,
                fromLocale: selectedOpt?.dataset?.fromLocale || null,
                errorBox,
                codeInput,
                nameInput,
            }, submitBtn);
        };

        submitBtn?.addEventListener('click', triggerSubmit);
        [nameInput, codeInput].forEach((inp) => {
            inp?.addEventListener('keydown', (e) => {
                if (e.key === 'Enter') {
                    e.preventDefault();
                    triggerSubmit();
                }
            });
        });
        this.scheduleFocus(() => nameInput?.focus());
    }

    async submitCreateMenu(formState, submitBtn) {
        if (!this.createMenuUrlValue || this.isSaving || this.isManagingMenu) {
            return;
        }
        const name = String(formState.name || '').trim();
        const code = String(formState.code || '').trim();
        const showFormError = (msg) => {
            if (formState.errorBox && formState.errorBox.isConnected) {
                formState.errorBox.textContent = msg;
                formState.errorBox.hidden = false;
            } else {
                this.showToast(msg);
            }
        };
        if (!name) {
            showFormError(this.t('menu_name_required', 'Menü başlığı zorunludur'));
            formState.nameInput?.focus();
            return;
        }
        if (!/^[a-zA-Z0-9_-]{1,64}$/.test(code) || /^(?:CON|PRN|AUX|NUL|COM[1-9]|LPT[1-9])$/i.test(code)) {
            showFormError(this.t('invalid_menu_code', 'Geçersiz menü kodu (yalnızca a-z, 0-9, - ve _ kullanın)'));
            formState.codeInput?.focus();
            return;
        }
        if (this.dirty && !this.confirmAction(this.t('menu_switch_confirm', 'Kaydedilmemiş değişiklikler var. Başka menüye geçilsin mi?'))) {
            return;
        }

        if (this.localeAbortController) {
            this.localeAbortController.abort();
            this.localeAbortController = null;
        }
        if (this.menuAbortController) {
            this.menuAbortController.abort();
            this.menuAbortController = null;
        }
        this.abortPendingClone();
        if (formState.errorBox) {
            formState.errorBox.hidden = true;
        }
        this.isManagingMenu = true;
        if (submitBtn) {
            submitBtn.disabled = true;
        }
        const epochAtStart = this.menuContextEpoch || 0;
        const ctrl = this.trackAbortController();
        this.createMenuAbortController = ctrl;
        const localeKeys = (this.localeSummaries || []).map((s) => s.locale).filter(Boolean);
        const safeCreateUrl = this.resolveSameOriginApiUrl(this.createMenuUrlValue);

        try {
            if (!safeCreateUrl) {
                throw new Error(this.t('unsafe_url', 'Geçersiz URL protokolü'));
            }
            const response = await fetch(safeCreateUrl, {
                method: 'POST',
                headers: {
                    'Content-Type': 'application/json',
                    Accept: 'application/json',
                    'X-Requested-With': 'XMLHttpRequest',
                    'X-CSRF-TOKEN': this.csrfTokenValue,
                },
                body: JSON.stringify({
                    code,
                    name,
                    maxDepth: formState.maxDepth,
                    locale: this.localeValue || null,
                    fromCode: formState.fromCode || null,
                    fromLocale: formState.fromLocale || null,
                    locales: localeKeys.length >= 2 ? localeKeys : [],
                }),
                signal: ctrl.signal,
            });
            const data = await response.json().catch(() => ({}));
            if (
                !this.element.isConnected
                || this.createMenuAbortController !== ctrl
                || (this.menuContextEpoch || 0) !== epochAtStart
            ) {
                return;
            }
            if (response.status === 409 && data.code === 'menu_exists') {
                showFormError(this.t('menu_exists_error', 'Bu menü kodu zaten kullanılıyor'));
                formState.codeInput?.focus();
                return;
            }
            if (!response.ok) {
                throw new Error(data.error || 'HTTP ' + response.status);
            }
            if (this.activeUtilityModalType === 'create') {
                this.closeUtilityModal();
            }
            this.applyLoadedMenuPayload(data, code);
            if (this.hasMenuBarTarget && (!document.activeElement || document.activeElement === document.body || document.activeElement === document.documentElement)) {
                (this.menuBarTarget.querySelector('[data-open-create-menu]') || this.menuBarTarget.querySelector('[data-toggle-menu-switcher]'))?.focus();
            }
            this.showToast(`"${this.menuTitle}" ${this.t('menu_created_toast', 'menüsü oluşturuldu')}`);
        } catch (err) {
            if (err?.name !== 'AbortError' && this.element.isConnected && this.createMenuAbortController === ctrl && (this.menuContextEpoch || 0) === epochAtStart) {
                showFormError(err.message || this.t('save_error', 'Kaydedilirken bir hata oluştu'));
            }
        } finally {
            this.releaseAbortController(ctrl);
            if (this.createMenuAbortController === ctrl) {
                this.createMenuAbortController = null;
                this.isManagingMenu = false;
                if (submitBtn && submitBtn.isConnected) {
                    submitBtn.disabled = false;
                }
            }
        }
    }

    openEditMenuModal() {
        if (!this.hasUtilityModalTarget || !this.updateMenuUrlValue || this.isSaving || this.isManagingMenu) {
            return;
        }
        this.flushPendingSync();
        const active = this.captureActiveTriggerEl();
        this.closeMenuSwitcher();
        this.closeContextMenu();
        this.closeMoveModal();
        this.lastModalTriggerEl = active;
        const currentTreeDepth = this.getMaxListSubtreeDepth(this.items);
        const maxCeiling = Math.min(10, Math.max(1, Number(this.configuredMaxDepthValue) || 4, Number(this.maxDepthValue) || 4));
        const currentDepth = Math.min(maxCeiling, Math.max(1, Number(this.maxDepthValue) || maxCeiling));
        const depthOptions = Array.from({ length: maxCeiling }, (_, i) => i + 1);
        const safeSnippetCode = String(this.codeValue || '').replace(/\\/g, '\\\\').replace(/'/g, "\\'");
        const twigSnippet = `{{ liveux_menu('${safeSnippetCode}') }}`;
        const uid = this.instanceUid || 'i0';

        this.utilityModalTarget.hidden = false;
        this.utilityModalTarget.innerHTML = `
            <div class="lmb-modal" role="dialog" aria-modal="true" aria-label="${this.escapeAttr(this.t('edit_menu_modal_title', 'Menü Ayarlarını Düzenle'))}">
                <div class="lmb-modal-header">
                    <div class="lmb-card-title">${this.svgIcon('pencil', 15)} ${this.escapeHtml(this.t('edit_menu_modal_title', 'Menü Ayarlarını Düzenle'))}</div>
                    <button class="lmb-btn lmb-btn-icon lmb-btn-ghost" type="button" data-utility-close aria-label="${this.escapeAttr(this.t('cancel', 'Kapat'))}">${this.svgIcon('x', 15)}</button>
                </div>
                <div class="lmb-utility-body">
                    <div class="lmb-modal-form">
                        <div class="lmb-editor-grid">
                            <div>
                                <label class="lmb-label" for="lmb-edit-menu-name-${uid}">${this.escapeHtml(this.t('field_menu_name', 'Menü Başlığı'))}</label>
                                <input id="lmb-edit-menu-name-${uid}" class="lmb-input" type="text" maxlength="180" data-edit-name value="${this.escapeAttr(this.menuTitle || this.humanizeCode(this.codeValue))}" />
                            </div>
                            <div>
                                <label class="lmb-label" for="lmb-edit-menu-depth-${uid}">${this.escapeHtml(this.t('field_max_depth', 'Maksimum Ağaç Derinliği'))}</label>
                                <select id="lmb-edit-menu-depth-${uid}" class="lmb-select" data-edit-depth>
                                    ${depthOptions.map((d) => `<option value="${d}" ${d === currentDepth ? 'selected' : ''} ${d < currentTreeDepth ? 'disabled' : ''}>${d} ${this.escapeHtml(this.t('level', 'Seviye'))}</option>`).join('')}
                                </select>
                            </div>
                        </div>
                        <div>
                            <label class="lmb-label" for="lmb-edit-twig-snippet-${uid}">${this.escapeHtml(this.t('field_twig_usage', 'Twig Şablon Kullanımı'))}</label>
                            <div class="lmb-code-snippet-row">
                                <input id="lmb-edit-twig-snippet-${uid}" class="lmb-input lmb-code-snippet-input" type="text" readonly value="${this.escapeAttr(twigSnippet)}" data-twig-snippet />
                                <button class="lmb-btn lmb-btn-sm" type="button" data-copy-snippet>${this.svgIcon('copy', 12)} ${this.escapeHtml(this.t('copy_snippet', 'Kopyala'))}</button>
                            </div>
                        </div>
                        <div class="lmb-notice-banner lmb-notice-warning" role="alert" data-menu-form-error hidden></div>
                        <div class="lmb-modal-actions">
                            <button class="lmb-btn lmb-btn-sm lmb-btn-ghost" type="button" data-utility-close>${this.escapeHtml(this.t('cancel', 'İptal'))}</button>
                            <button class="lmb-btn lmb-btn-sm lmb-btn-primary" type="button" data-edit-submit>${this.svgIcon('check', 13)} ${this.escapeHtml(this.t('save_menu_settings', 'Ayarları Kaydet'))}</button>
                        </div>
                    </div>
                    ${this.deleteMenuUrlValue ? `
                        <div class="lmb-danger-zone">
                            <div class="lmb-danger-zone-copy">
                                <strong>${this.escapeHtml(this.t('delete_menu_btn', 'Menüyü Sil'))}</strong><br />
                                <span style="color:var(--lmb-text-muted);">${this.escapeHtml(this.t('delete_menu_hint', 'Bu menüyü ve tüm dil varyantlarını kalıcı olarak siler.'))}</span>
                            </div>
                            <button class="lmb-btn lmb-btn-sm lmb-btn-danger" type="button" data-delete-menu>${this.svgIcon('trash', 13)} ${this.escapeHtml(this.t('delete_menu_btn', 'Menüyü Sil'))}</button>
                        </div>
                    ` : ''}
                </div>
            </div>
        `;
        this.bindUtilityModalChrome('edit');

        const nameInput = this.utilityModalTarget.querySelector('[data-edit-name]');
        const depthSelect = this.utilityModalTarget.querySelector('[data-edit-depth]');
        const errorBox = this.utilityModalTarget.querySelector('[data-menu-form-error]');
        const submitBtn = this.utilityModalTarget.querySelector('[data-edit-submit]');
        const deleteBtn = this.utilityModalTarget.querySelector('[data-delete-menu]');

        this.utilityModalTarget.querySelector('[data-copy-snippet]')?.addEventListener('click', () => {
            this.copyTextToClipboard(twigSnippet);
        });
        submitBtn?.addEventListener('click', () => {
            this.submitUpdateMenu({
                name: nameInput?.value || '',
                maxDepth: Number(depthSelect?.value) || currentDepth,
                errorBox,
                nameInput,
            }, submitBtn);
        });
        nameInput?.addEventListener('keydown', (e) => {
            if (e.key === 'Enter') {
                e.preventDefault();
                submitBtn?.click();
            }
        });
        deleteBtn?.addEventListener('click', () => {
            this.deleteCurrentMenu(deleteBtn);
        });
        this.scheduleFocus(() => nameInput?.focus());
    }

    async submitUpdateMenu(formState, submitBtn, forceOverwrite = false) {
        if (!this.updateMenuUrlValue || this.isSaving || this.isManagingMenu) {
            return;
        }
        const name = String(formState.name || '').trim();
        const showFormError = (msg) => {
            if (formState.errorBox && formState.errorBox.isConnected) {
                formState.errorBox.textContent = msg;
                formState.errorBox.hidden = false;
            } else {
                this.showToast(msg);
            }
        };
        if (!name) {
            showFormError(this.t('menu_name_required', 'Menü başlığı zorunludur'));
            formState.nameInput?.focus();
            return;
        }
        const currentTreeDepth = this.getMaxListSubtreeDepth(this.items);
        if (currentTreeDepth > formState.maxDepth) {
            showFormError(this.t('max_depth_conflict', 'Mevcut menü ağacı seçilen derinlik sınırını aşıyor'));
            return;
        }

        if (this.localeAbortController) {
            this.localeAbortController.abort();
            this.localeAbortController = null;
        }
        if (this.menuAbortController) {
            this.menuAbortController.abort();
            this.menuAbortController = null;
        }
        this.abortPendingClone();
        if (formState.errorBox) {
            formState.errorBox.hidden = true;
        }
        this.isManagingMenu = true;
        if (submitBtn) {
            submitBtn.disabled = true;
        }
        const force = forceOverwrite === true;
        const epochAtStart = this.menuContextEpoch || 0;
        const codeAtStart = this.codeValue;
        const localeAtStart = this.localeValue;
        const ctrl = this.trackAbortController();
        this.updateMenuAbortController = ctrl;
        const safeUpdateUrl = this.resolveSameOriginApiUrl(this.updateMenuUrlValue);

        try {
            if (!safeUpdateUrl) {
                throw new Error(this.t('unsafe_url', 'Geçersiz URL protokolü'));
            }
            const response = await fetch(safeUpdateUrl, {
                method: 'POST',
                headers: {
                    'Content-Type': 'application/json',
                    Accept: 'application/json',
                    'X-Requested-With': 'XMLHttpRequest',
                    'X-CSRF-TOKEN': this.csrfTokenValue,
                },
                body: JSON.stringify({
                    code: codeAtStart,
                    locale: localeAtStart || null,
                    name,
                    maxDepth: formState.maxDepth,
                    expectedVersion: this.versionValue || null,
                    forceOverwrite: force,
                }),
                signal: ctrl.signal,
            });
            const data = await response.json().catch(() => ({}));
            if (
                !this.element.isConnected
                || this.updateMenuAbortController !== ctrl
                || (this.menuContextEpoch || 0) !== epochAtStart
                || this.codeValue !== codeAtStart
                || this.localeValue !== localeAtStart
            ) {
                return;
            }
            if (response.status === 409 && data.code === 'version_conflict' && !force) {
                if (this.confirmAction(this.t('version_conflict_confirm', 'Bu menü başka bir oturumda değiştirilmiş. Yine de üzerine yazmak istiyor musunuz?'))) {
                    this.updateMenuAbortController = null;
                    this.releaseAbortController(ctrl);
                    this.isManagingMenu = false;
                    await this.submitUpdateMenu(formState, submitBtn, true);
                }
                return;
            }
            if (!response.ok) {
                throw new Error(data.error || 'HTTP ' + response.status);
            }

            const prevDepth = this.maxDepthValue;
            this.menuTitle = typeof data.name === 'string' && data.name.trim() !== '' ? data.name.trim() : name;
            if (typeof data.maxDepth === 'number' && data.maxDepth >= 1 && data.maxDepth <= 10) {
                this.maxDepthValue = data.maxDepth;
            }
            if (typeof data.version === 'string' && data.version !== '') {
                this.versionValue = data.version;
            }
            if (data.hasDraft !== undefined) {
                this.hasDraftValue = Boolean(data.hasDraft);
                const currentLoc = this.getEffectiveLocaleKey();
                this.localeSummaries.forEach((s) => {
                    if (s.locale === currentLoc) {
                        s.hasDraft = this.hasDraftValue;
                    }
                });
            }
            if (Array.isArray(data.availableMenus)) {
                this.availableMenus = data.availableMenus;
            }
            if (this.maxDepthValue < prevDepth) {
                const fitsDepth = (snap) => !Array.isArray(snap) || snap.every((n) => this.getSubtreeDepth(n) <= this.maxDepthValue);
                const filterPaired = (snaps, healths) => {
                    const nextSnaps = [];
                    const nextHealths = [];
                    snaps.forEach((snap, idx) => {
                        if (fitsDepth(snap)) {
                            nextSnaps.push(snap);
                            if (Array.isArray(healths) && idx < healths.length) {
                                nextHealths.push(healths[idx]);
                            }
                        }
                    });
                    return [nextSnaps, nextHealths];
                };
                [this.history, this.healthHistory] = filterPaired(this.history, this.healthHistory);
                [this.future, this.healthFuture] = filterPaired(this.future, this.healthFuture);
            }
            this.syncCurrentMenuInCatalog();
            this.syncDomValuesSnapshot();
            this.renderInsertTargetOptions();
            this.renderMenuBar();
            this.renderServerDraftBanner();
            this.renderLocaleBar();
            if (this.maxDepthValue !== prevDepth) {
                this.renderTree(false);
            } else {
                this.updateMetaUI();
            }
            if (this.activeUtilityModalType === 'edit') {
                this.closeUtilityModal();
            }
            if (this.hasMenuBarTarget && (!document.activeElement || document.activeElement === document.body || document.activeElement === document.documentElement)) {
                this.menuBarTarget.querySelector('[data-open-edit-menu]')?.focus();
            }
            this.showToast(this.t('menu_updated_toast', 'Menü ayarları güncellendi'));
        } catch (err) {
            if (
                err?.name !== 'AbortError'
                && this.element.isConnected
                && this.updateMenuAbortController === ctrl
                && (this.menuContextEpoch || 0) === epochAtStart
                && this.codeValue === codeAtStart
                && this.localeValue === localeAtStart
            ) {
                showFormError(err.message || this.t('save_error', 'Kaydedilirken bir hata oluştu'));
            }
        } finally {
            this.releaseAbortController(ctrl);
            if (this.updateMenuAbortController === ctrl) {
                this.updateMenuAbortController = null;
                this.isManagingMenu = false;
                if (submitBtn && submitBtn.isConnected) {
                    submitBtn.disabled = false;
                }
            }
        }
    }

    async copyTextToClipboard(text) {
        try {
            if (navigator?.clipboard?.writeText) {
                await navigator.clipboard.writeText(text);
                this.showToast(this.t('snippet_copied_toast', 'Twig kullanım kodu kopyalandı'));
                return;
            }
        } catch {
            // Fall through to selection copy fallback.
        }
        const snippetInput = this.hasUtilityModalTarget ? this.utilityModalTarget.querySelector('[data-twig-snippet]') : null;
        if (snippetInput) {
            snippetInput.focus();
            snippetInput.select();
            try {
                if (document.execCommand('copy')) {
                    this.showToast(this.t('snippet_copied_toast', 'Twig kullanım kodu kopyalandı'));
                }
            } catch {
                // Clipboard unavailable.
            }
        }
    }

    async deleteCurrentMenu(deleteBtn) {
        if (!this.deleteMenuUrlValue || this.isSaving || this.isManagingMenu) {
            return;
        }
        if (!this.confirmAction(this.t('menu_delete_confirm', 'Bu menüyü kalıcı olarak silmek istediğinize emin misiniz?'))) {
            return;
        }
        clearTimeout(this.draftSyncTimer);
        this.draftSyncTimer = null;
        if (this.localeAbortController) {
            this.localeAbortController.abort();
            this.localeAbortController = null;
        }
        if (this.menuAbortController) {
            this.menuAbortController.abort();
            this.menuAbortController = null;
        }
        this.abortPendingClone();
        this.isManagingMenu = true;
        if (deleteBtn) {
            deleteBtn.disabled = true;
        }
        const deletedCode = this.codeValue;
        const epochAtStart = this.menuContextEpoch || 0;
        const ctrl = this.trackAbortController();
        this.deleteMenuAbortController = ctrl;
        const safeDeleteUrl = this.resolveSameOriginApiUrl(this.deleteMenuUrlValue);

        try {
            if (!safeDeleteUrl) {
                throw new Error(this.t('unsafe_url', 'Geçersiz URL protokolü'));
            }
            const response = await fetch(safeDeleteUrl, {
                method: 'POST',
                headers: {
                    'Content-Type': 'application/json',
                    Accept: 'application/json',
                    'X-Requested-With': 'XMLHttpRequest',
                    'X-CSRF-TOKEN': this.csrfTokenValue,
                },
                body: JSON.stringify({ code: deletedCode }),
                signal: ctrl.signal,
            });
            const data = await response.json().catch(() => ({}));
            if (
                !this.element.isConnected
                || this.deleteMenuAbortController !== ctrl
                || this.codeValue !== deletedCode
                || (this.menuContextEpoch || 0) !== epochAtStart
            ) {
                return;
            }
            if (!response.ok) {
                throw new Error(data.error || 'HTTP ' + response.status);
            }
            this.clearAllLocalDraftsForCode(deletedCode);
            this.availableMenus = Array.isArray(data.availableMenus) ? data.availableMenus : [];
            const remaining = Array.from(new Set(this.availableMenus.map((m) => m.code).filter((c) => c && c !== deletedCode)));
            if (this.activeUtilityModalType === 'edit') {
                this.closeUtilityModal();
            }
            if (remaining.length > 0 && this.loadUrlTemplateValue) {
                this.dirty = false;
                const switched = await this.switchMenu(remaining[0], { skipConfirm: true, allowDuringManage: true });
                if (switched) {
                    if (this.hasMenuBarTarget && (!document.activeElement || document.activeElement === document.body || document.activeElement === document.documentElement)) {
                        (this.menuBarTarget.querySelector('[data-toggle-menu-switcher]') || this.menuBarTarget.querySelector('[data-open-create-menu]'))?.focus();
                    }
                    this.showToast(this.t('menu_deleted_toast', 'Menü silindi'));
                    return;
                }
                if (!this.element.isConnected || this.codeValue !== deletedCode || this.menuAbortController !== null || this.localeAbortController !== null || this.isSaving) {
                    return;
                }
                // Switch to remaining menu failed (e.g. transient network error): move active context off deletedCode
                // so a subsequent Save cannot silently re-create the deleted menu, while keeping state clean.
                const fallbackCode = remaining[0];
                const fallbackMeta = this.availableMenus.find((m) => m.code === fallbackCode && (m.locale || '') === this.getEffectiveLocaleKey())
                    || this.availableMenus.find((m) => m.code === fallbackCode)
                    || null;
                this.codeValue = fallbackCode;
                this.menuTitle = fallbackMeta?.name || this.humanizeCode(fallbackCode);
                if (typeof fallbackMeta?.maxDepth === 'number' && fallbackMeta.maxDepth >= 1 && fallbackMeta.maxDepth <= 10) {
                    this.maxDepthValue = fallbackMeta.maxDepth;
                }
                this.items = [];
                this.versionValue = 'unloaded';
                this.hasDraftValue = Boolean(fallbackMeta?.hasDraft);
                this.brokenIds.clear();
                this.staleLabels = {};
                this.localeSummaries.forEach((s) => {
                    const match = (this.availableMenus || []).find((m) => m.code === fallbackCode && (m.locale || '') === s.locale);
                    s.savedItemCount = match ? (Number(match.itemCount) || 0) : 0;
                    s.itemCount = s.savedItemCount;
                    s.hasDraft = match ? Boolean(match.hasDraft) : false;
                });
                this.clearHistoryStacks();
                this.cleanSnapshotJson = JSON.stringify(this.items);
                this.dirty = false;
                this.mutationSeq++;
                this.menuContextEpoch = (this.menuContextEpoch || 0) + 1;
                this.insertTarget = 'root:bottom';
                this.lastInsertTargetSig = null;
                this.resetTransientUiState({ clearSearch: true, clearCollapsed: true });
                this.syncDomValuesSnapshot(this.items);
                this.renderMenuBar();
                this.renderTree(false);
                this.refreshLoadedSources();
                this.syncHiddenInput(false);
                this.syncBrowserEditorUrl();
                if (this.hasMenuBarTarget && (!document.activeElement || document.activeElement === document.body || document.activeElement === document.documentElement)) {
                    (this.menuBarTarget.querySelector('[data-toggle-menu-switcher]') || this.menuBarTarget.querySelector('[data-open-create-menu]'))?.focus();
                }
                this.showToast(`${this.t('menu_deleted_toast', 'Menü silindi')} — ${this.t('load_error', 'Yükleme başarısız oldu')}`);
                return;
            }
            this.codeValue = 'main';
            this.items = [];
            this.maxDepthValue = Math.min(10, Math.max(1, Number(this.configuredMaxDepthValue) || 4));
            this.versionValue = 'absent';
            this.hasDraftValue = false;
            this.brokenIds.clear();
            this.staleLabels = {};
            this.menuTitle = this.humanizeCode('main');
            this.localeSummaries.forEach((s) => {
                s.savedItemCount = 0;
                s.itemCount = 0;
                s.hasDraft = false;
            });
            this.clearHistoryStacks();
            this.cleanSnapshotJson = JSON.stringify(this.items);
            this.dirty = false;
            this.mutationSeq++;
            this.menuContextEpoch = (this.menuContextEpoch || 0) + 1;
            this.insertTarget = 'root:bottom';
            this.lastInsertTargetSig = null;
            this.resetTransientUiState({ clearSearch: true, clearCollapsed: true });
            this.checkLocalDraft();
            this.syncCurrentMenuInCatalog();
            this.syncDomValuesSnapshot(this.items, {
                brokenIds: Array.from(this.brokenIds),
                staleLabels: this.staleLabels,
            });
            this.renderTree(false);
            this.refreshLoadedSources();
            this.syncHiddenInput(false);
            this.syncBrowserEditorUrl();
            if (this.hasMenuBarTarget && (!document.activeElement || document.activeElement === document.body || document.activeElement === document.documentElement)) {
                (this.menuBarTarget.querySelector('[data-toggle-menu-switcher]') || this.menuBarTarget.querySelector('[data-open-create-menu]'))?.focus();
            }
            this.showToast(this.t('menu_deleted_toast', 'Menü silindi'));
        } catch (err) {
            if (err?.name !== 'AbortError' && this.element.isConnected) {
                this.showToast(err.message || this.t('save_error', 'Kaydedilirken bir hata oluştu'));
            }
        } finally {
            this.releaseAbortController(ctrl);
            if (this.deleteMenuAbortController === ctrl) {
                this.deleteMenuAbortController = null;
                this.isManagingMenu = false;
                if (deleteBtn && deleteBtn.isConnected) {
                    deleteBtn.disabled = false;
                }
            }
        }
    }

    async cloneFromMenu(fromCode, fromLocale, triggerBtn = null) {
        if (!this.cloneUrlValue || this.isCloning || this.isSaving || this.isManagingMenu) {
            return;
        }
        this.isCloning = true;
        const codeAtStart = this.codeValue;
        const localeAtStart = this.localeValue;
        const epochAtStart = this.menuContextEpoch || 0;
        const ctrl = this.trackAbortController();
        this.cloneAbortController = ctrl;
        if (triggerBtn) {
            triggerBtn.disabled = true;
        }
        const safeCloneUrl = this.resolveSameOriginApiUrl(this.cloneUrlValue);
        try {
            if (!safeCloneUrl) {
                throw new Error(this.t('unsafe_url', 'Geçersiz URL protokolü'));
            }
            const response = await fetch(safeCloneUrl, {
                method: 'POST',
                headers: {
                    'Content-Type': 'application/json',
                    Accept: 'application/json',
                    'X-Requested-With': 'XMLHttpRequest',
                    'X-CSRF-TOKEN': this.csrfTokenValue,
                },
                body: JSON.stringify({ fromCode, fromLocale }),
                signal: ctrl.signal,
            });
            const payload = await response.json().catch(() => ({}));
            if (
                !this.element.isConnected
                || this.cloneAbortController !== ctrl
                || this.isSaving
                || this.isManagingMenu
                || this.codeValue !== codeAtStart
                || this.localeValue !== localeAtStart
                || (this.menuContextEpoch || 0) !== epochAtStart
            ) {
                return;
            }
            if (!response.ok || !Array.isArray(payload.items)) {
                throw new Error(payload.error || 'HTTP ' + response.status);
            }
            this.pushHistory();
            this.ingestServerIconMeta(payload);
            this.brokenIds = new Set(Array.isArray(payload.brokenIds) ? payload.brokenIds.map(String) : []);
            this.staleLabels = payload.staleLabels && typeof payload.staleLabels === 'object' && !Array.isArray(payload.staleLabels) ? payload.staleLabels : {};
            this.items = this.sanitizeImportedTree(payload.items, this.maxDepthValue, MAX_SERVER_NODES);
            this.resetTransientUiState({ clearSearch: true, clearCollapsed: true });
            this.renderTree();
            this.showToast(this.t('cloned_toast', 'Menü öğeleri kopyalandı'));
        } catch (err) {
            if (err?.name !== 'AbortError' && this.element.isConnected && this.codeValue === codeAtStart && this.localeValue === localeAtStart && (this.menuContextEpoch || 0) === epochAtStart) {
                this.showToast(err.message || this.t('load_error', 'Yükleme başarısız oldu'));
            }
        } finally {
            if (this.cloneAbortController === ctrl) {
                this.cloneAbortController = null;
            }
            this.releaseAbortController(ctrl);
            this.isCloning = false;
            if (triggerBtn && triggerBtn.isConnected) {
                triggerBtn.disabled = false;
            }
        }
    }

    exportJson() {
        this.flushPendingSync();
        if (this.focusFirstInvalidEditorInput()) {
            return;
        }
        const payload = JSON.stringify({
            code: this.codeValue,
            name: this.menuTitle || this.humanizeCode(this.codeValue),
            locale: this.localeValue || null,
            maxDepth: this.maxDepthValue,
            items: this.items,
        }, null, 2);
        const blob = new Blob([payload], { type: 'application/json' });
        const url = URL.createObjectURL(blob);
        const a = document.createElement('a');
        a.href = url;
        const safeCode = String(this.codeValue || 'export').replace(/[^a-zA-Z0-9_-]+/g, '_') || 'export';
        const safeLocale = String(this.localeValue || '').replace(/[^a-zA-Z0-9_-]+/g, '_');
        const locPart = safeLocale ? `-${safeLocale}` : '';
        a.download = `menu-${safeCode}${locPart}.json`;
        document.body.appendChild(a);
        a.click();
        a.remove();
        setTimeout(() => URL.revokeObjectURL(url), 1000);
    }

    triggerImportJson() {
        if (this.hasImportFileInputTarget) {
            this.importFileInputTarget.value = '';
            this.importFileInputTarget.click();
        }
    }

    handleImportJson(event) {
        const file = event.currentTarget.files?.[0];
        if (!file) {
            return;
        }
        if (file.size > MAX_IMPORT_FILE_BYTES) {
            this.showToast(this.t('import_error', 'Geçersiz JSON menü dosyası'));
            return;
        }
        const codeAtStart = this.codeValue;
        const localeAtStart = this.localeValue;
        const epochAtStart = this.menuContextEpoch || 0;
        const importSeq = (this.importSeq || 0) + 1;
        this.importSeq = importSeq;
        const reader = new FileReader();
        reader.onerror = () => {
            if (this.element.isConnected && this.importSeq === importSeq) {
                this.showToast(this.t('import_error', 'Geçersiz JSON menü dosyası'));
            }
        };
        reader.onload = () => {
            if (!this.element.isConnected || this.importSeq !== importSeq || this.codeValue !== codeAtStart || this.localeValue !== localeAtStart || (this.menuContextEpoch || 0) !== epochAtStart) {
                return;
            }
            try {
                const parsed = JSON.parse(String(reader.result || ''));
                const importedItems = Array.isArray(parsed) ? parsed : (Array.isArray(parsed?.items) ? parsed.items : null);
                if (!importedItems) {
                    throw new Error('invalid');
                }
                let wasTruncated = false;
                const sanitized = this.sanitizeImportedTree(importedItems, this.maxDepthValue, MAX_IMPORT_NODES, () => {
                    wasTruncated = true;
                });
                this.pushHistory();
                this.items = sanitized;
                this.brokenIds.clear();
                this.staleLabels = {};
                this.resetTransientUiState({ clearSearch: true, clearCollapsed: true });
                this.renderTree();
                this.showToast(wasTruncated
                    ? `${this.t('imported_toast', 'JSON menü içe aktarıldı')} (${MAX_IMPORT_NODES})`
                    : this.t('imported_toast', 'JSON menü içe aktarıldı'));
            } catch {
                this.showToast(this.t('import_error', 'Geçersiz JSON menü dosyası'));
            }
        };
        reader.readAsText(file);
    }

    updateMetaUI() {
        const total = this.treeIndex ? this.treeIndex.byId.size : this.countNodes(this.items);
        if (this.hasItemCountTarget) {
            if ((this.searchQuery.trim() !== '' || this.activeFilter !== 'all') && this.lastFilterState) {
                this.itemCountTarget.textContent = `${this.lastFilterState.matchIds.size} / ${total}`;
            } else {
                this.itemCountTarget.textContent = `${total}`;
            }
        }
        if (this.hasMobileItemCountTarget) {
            this.mobileItemCountTarget.textContent = `${total}`;
        }
        if (this.hasDirtyBadgeTarget) {
            const showDirty = this.dirty && Boolean(this.saveUrlValue) && !this.hasHiddenInputTarget;
            this.dirtyBadgeTarget.classList.toggle('is-visible', showDirty);
            this.dirtyBadgeTarget.setAttribute('aria-hidden', showDirty ? 'false' : 'true');
        }
        if (this.hasServerDraftBadgeTarget) {
            this.serverDraftBadgeTarget.hidden = !this.hasDraftValue;
        }
        if (this.hasUndoBtnTarget) {
            this.undoBtnTarget.disabled = this.history.length === 0;
        }
        if (this.hasRedoBtnTarget) {
            this.redoBtnTarget.disabled = this.future.length === 0;
        }
    }

    scheduleHiddenInputSync() {
        clearTimeout(this.draftSyncTimer);
        this.draftSyncTimer = setTimeout(() => {
            this.draftSyncTimer = null;
            if (this.element.isConnected) {
                this.syncHiddenInput(true);
            }
        }, 250);
    }

    flushPendingSync() {
        if (this.draftSyncTimer !== null) {
            clearTimeout(this.draftSyncTimer);
            this.draftSyncTimer = null;
            this.syncHiddenInput(true);
        }
    }

    syncHiddenInput(emitEvent = true) {
        clearTimeout(this.draftSyncTimer);
        this.draftSyncTimer = null;
        if (this.hasHiddenInputTarget) {
            const nextJson = JSON.stringify(this.items);
            const changed = this.hiddenInputTarget.value !== nextJson;
            this.hiddenInputTarget.value = nextJson;
            if (emitEvent && changed && typeof Event !== 'undefined' && typeof this.hiddenInputTarget.dispatchEvent === 'function') {
                this.hiddenInputTarget.dispatchEvent(new Event('input', { bubbles: true }));
                this.hiddenInputTarget.dispatchEvent(new Event('change', { bubbles: true }));
            }
        }
        if (emitEvent) {
            if (!this.hasHiddenInputTarget) {
                this.persistLocalDraft();
            }
            this.dispatch('changed', { detail: { code: this.codeValue, items: this.items } });
        }
    }

    trackAbortController() {
        if (!this.activeAbortControllers) {
            this.activeAbortControllers = new Set();
        }
        const ctrl = new AbortController();
        this.activeAbortControllers.add(ctrl);
        return ctrl;
    }

    releaseAbortController(ctrl) {
        if (ctrl && this.activeAbortControllers) {
            this.activeAbortControllers.delete(ctrl);
        }
    }

    scheduleFocus(fn) {
        if (this.focusRafId !== null) {
            cancelAnimationFrame(this.focusRafId);
        }
        this.focusRafId = requestAnimationFrame(() => {
            this.focusRafId = null;
            if (this.element.isConnected) {
                fn();
            }
        });
    }

    closeIconPickerState() {
        this.iconPickerOpen = false;
        this.iconPickerQuery = '';
        clearTimeout(this.iconSearchTimer);
        this.iconSearchTimer = null;
        clearTimeout(this.iconPreviewTimer);
        this.iconPreviewTimer = null;
        if (this.iconAbortController) {
            this.iconAbortController.abort();
            this.iconAbortController = null;
        }
        if (this.iconPreviewAbortController) {
            this.iconPreviewAbortController.abort();
            this.iconPreviewAbortController = null;
        }
        if (this.iconPickerState) {
            this.iconPickerState.loading = false;
            this.iconPickerState.error = false;
            this.iconPickerState.items = [];
        }
    }

    getEffectiveLocaleKey() {
        if (this.localeValue) {
            return this.localeValue;
        }
        if (Array.isArray(this.localeSummaries) && this.localeSummaries.length > 0) {
            return String(this.localeSummaries[0].locale || '');
        }
        return '';
    }

    displayLabel(node) {
        if (!node) {
            return '';
        }
        if (node.type === 'divider') {
            return this.t('divider_label', 'Ayırıcı Çizgi');
        }
        return String(node.label ?? '');
    }

    duplicateNodeById(id) {
        const ctx = this.findNodeContext(id);
        if (!ctx) {
            return;
        }
        this.pushHistory();
        const copy = structuredClone(ctx.node);
        this.reassignIds(copy);
        const copyHealth = (origNode, dupNode) => {
            if (!origNode || !dupNode) {
                return;
            }
            if (this.brokenIds.has(origNode.id)) {
                this.brokenIds.add(dupNode.id);
            }
            if (this.staleLabels && Object.hasOwn(this.staleLabels, origNode.id)) {
                this.staleLabels[dupNode.id] = this.staleLabels[origNode.id];
            }
            if (Array.isArray(origNode.children) && Array.isArray(dupNode.children)) {
                const len = Math.min(origNode.children.length, dupNode.children.length);
                for (let i = 0; i < len; i++) {
                    copyHealth(origNode.children[i], dupNode.children[i]);
                }
            }
        };
        copyHealth(ctx.node, copy);
        if (copy.type !== 'divider') {
            const base = String(copy.label ?? '').slice(0, 251);
            copy.label = `${base} (2)`;
        }
        ctx.list.splice(ctx.index + 1, 0, copy);
        this.renderTree();
        this.highlightMovedNode(copy.id);
    }

    buildTreeIndex(list) {
        const byId = new Map();
        const parentById = new Map();
        const depthById = new Map();
        const subtreeDepthById = new Map();
        const countById = new Map();

        const walk = (nodes, parent, depth) => {
            let maxChildDepth = 0;
            let totalCount = 0;
            nodes.forEach((node) => {
                byId.set(node.id, node);
                parentById.set(node.id, parent);
                depthById.set(node.id, depth);
                const children = Array.isArray(node.children) ? node.children : [];
                let nodeSubDepth = 1;
                let nodeCount = 1;
                if (children.length > 0) {
                    const res = walk(children, node, depth + 1);
                    nodeSubDepth = 1 + res.maxDepth;
                    nodeCount = 1 + res.count;
                }
                subtreeDepthById.set(node.id, nodeSubDepth);
                countById.set(node.id, nodeCount);
                if (nodeSubDepth > maxChildDepth) {
                    maxChildDepth = nodeSubDepth;
                }
                totalCount += nodeCount;
            });
            return { maxDepth: maxChildDepth, count: totalCount };
        };

        const rootStats = walk(list || [], null, 1);
        return { byId, parentById, depthById, subtreeDepthById, countById, maxTreeDepth: rootStats.maxDepth };
    }

    resetTransientUiState({ clearSearch = false, clearCollapsed = false } = {}) {
        clearTimeout(this.filterTimer);
        this.filterTimer = null;
        this.cancelDrag();
        this.closeMenuSwitcher();
        this.closeContextMenu();
        this.closeMoveModal();
        this.closeUtilityModal();
        this.closeIconPickerState();
        this.editorFieldHistoryKey = null;
        this.customRolesModeForId = null;
        this.openEditorId = null;
        this.movingNodeId = null;
        this.selectMode = false;
        this.selectedIds.clear();
        if (this.hasSelectModeBtnTarget) {
            this.selectModeBtnTarget.classList.remove('is-active');
            this.selectModeBtnTarget.setAttribute('aria-pressed', 'false');
        }
        if (clearCollapsed) {
            this.collapsedIds.clear();
        }
        if (clearSearch) {
            this.searchQuery = '';
            this.activeFilter = 'all';
            if (this.hasTreeSearchInputTarget) {
                this.treeSearchInputTarget.value = '';
            }
        }
    }

    normalizeNodeMaps(list) {
        if (!Array.isArray(list)) {
            return [];
        }
        const rawConfiguredExtra = (Object.hasOwn(this, 'extraFieldsValue') || this.element) ? this.extraFieldsValue : null;
        const configuredExtra = rawConfiguredExtra && typeof rawConfiguredExtra === 'object' && !Array.isArray(rawConfiguredExtra)
            ? rawConfiguredExtra
            : {};
        const toPlainObject = (val) => {
            if (!val || typeof val !== 'object' || Array.isArray(val)) {
                return {};
            }
            const clean = {};
            for (const [k, v] of Object.entries(val)) {
                if (!FORBIDDEN_MAP_KEYS.has(k.toLowerCase())) {
                    clean[k] = v;
                }
            }
            return clean;
        };
        const sanitizeExtraUrls = (extraMap) => {
            for (const [k, v] of Object.entries(extraMap)) {
                const cfgType = Object.hasOwn(configuredExtra, k) ? configuredExtra[k]?.type : null;
                const isUrlField = k === 'bannerUrl' || k === 'bannerImage' || cfgType === 'url' || cfgType === 'image';
                if (!isUrlField || v === null || v === undefined || v === '') {
                    continue;
                }
                if (typeof v !== 'string') {
                    delete extraMap[k];
                    continue;
                }
                const trimmed = v.trim();
                const isImageField = k === 'bannerImage' || cfgType === 'image';
                if (trimmed !== '' && (trimmed.length > 2048 || !this.isSafeUrl(v, {
                    allowRelative: true,
                    allowMailtoTel: !isImageField,
                    allowFragmentOnly: !isImageField,
                }))) {
                    delete extraMap[k];
                }
            }
            return extraMap;
        };
        const seenIds = new Set();
        const walk = (nodes, depth = 1) => {
            if (depth > 12) {
                return [];
            }
            const cleaned = [];
            nodes.forEach((node) => {
                if (!node || typeof node !== 'object' || Array.isArray(node)) {
                    return;
                }
                const rawId = node.id !== null && node.id !== undefined ? String(node.id).trim() : '';
                let nextId = rawId !== '' && /^[a-zA-Z0-9_.:-]{1,100}$/.test(rawId) ? rawId : this.generateId();
                if (seenIds.has(nextId)) {
                    nextId = this.generateId();
                }
                seenIds.add(nextId);
                node.id = nextId;
                if (typeof node.url !== 'string') {
                    node.url = '';
                } else {
                    const trimmedUrl = node.url.trim();
                    if (trimmedUrl === '' || trimmedUrl.length > 2048 || !this.isSafeUrl(node.url)) {
                        node.url = '';
                    }
                }
                node.routeParams = toPlainObject(node.routeParams);
                node.attributes = toPlainObject(node.attributes);
                node.extra = sanitizeExtraUrls(toPlainObject(node.extra));
                if (!Array.isArray(node.roles)) {
                    node.roles = [];
                }
                node.children = Array.isArray(node.children) && node.children.length ? walk(node.children, depth + 1) : [];
                cleaned.push(node);
            });
            return cleaned;
        };
        return walk(list);
    }

    ingestServerIconMeta(payload) {
        if (!payload || typeof payload !== 'object') {
            return;
        }
        if (payload.iconSvgs && typeof payload.iconSvgs === 'object' && !Array.isArray(payload.iconSvgs)) {
            Object.entries(payload.iconSvgs).forEach(([k, v]) => {
                this.cacheSvg(k, v);
            });
        }
        if (Array.isArray(payload.lockedIcons)) {
            payload.lockedIcons.forEach((n) => {
                if (typeof n === 'string' && n.trim() !== '') {
                    this.lockedIcons.add(n.trim());
                }
            });
        }
    }

    removeNodesByIds(list, idSet, onRemove = null) {
        const kept = [];
        list.forEach((node) => {
            if (idSet.has(node.id)) {
                if (typeof onRemove === 'function') {
                    onRemove(node);
                }
                return;
            }
            if (Array.isArray(node.children) && node.children.length) {
                node.children = this.removeNodesByIds(node.children, idSet, onRemove);
            }
            kept.push(node);
        });
        return kept;
    }

    decodeHtmlEntitiesForUrl(raw) {
        const namedMap = {
            colon: ':',
            tab: '\t',
            newline: '\n',
            sol: '/',
            bsol: '\\',
            num: '#',
            quest: '?',
            commat: '@',
            period: '.',
            plus: '+',
            percnt: '%',
            lsqb: '[',
            lbrack: '[',
            rsqb: ']',
            rbrack: ']',
            amp: '&',
            quot: '"',
            apos: "'",
            lt: '<',
            gt: '>',
            grave: '`',
            lcub: '{',
            lbrace: '{',
            rcub: '}',
            rbrace: '}',
            verbar: '|',
            vert: '|',
            hat: '^',
        };
        return raw.replace(/&#x0*([0-9a-f]+);?|&#0*(\d+);?|&(colon|tab|newline|sol|bsol|num|quest|commat|period|plus|percnt|lsqb|lbrack|rsqb|rbrack|amp|quot|apos|lt|gt|grave|lcub|lbrace|rcub|rbrace|verbar|vert|hat);/gi, (match, hex, dec, named) => {
            if (hex !== undefined) {
                if (hex.length > 6) {
                    return '\uFFFD';
                }
                const cp = parseInt(hex, 16);
                return Number.isFinite(cp) && cp > 0 && cp <= 0x10FFFF && (cp < 0xD800 || cp > 0xDFFF)
                    ? String.fromCodePoint(cp)
                    : '\uFFFD';
            }
            if (dec !== undefined) {
                if (dec.length > 7) {
                    return '\uFFFD';
                }
                const cp = parseInt(dec, 10);
                return Number.isFinite(cp) && cp > 0 && cp <= 0x10FFFF && (cp < 0xD800 || cp > 0xDFFF)
                    ? String.fromCodePoint(cp)
                    : '\uFFFD';
            }
            return namedMap[String(named).toLowerCase()] ?? match;
        });
    }

    resolveSameOriginApiUrl(rawUrl) {
        if (typeof rawUrl !== 'string' || /[\x00-\x1F\x7F]/.test(rawUrl)) {
            return null;
        }
        const trimmed = rawUrl.trim();
        if (trimmed === '' || trimmed.startsWith('//') || trimmed.startsWith('\\') || trimmed.startsWith('/\\')) {
            return null;
        }
        const decoded = this.decodeHtmlEntitiesForUrl(trimmed);
        const compactDecoded = decoded.replace(/[\x00-\x20\x7F]+/g, '');
        if (compactDecoded.startsWith('//') || compactDecoded.startsWith('\\') || compactDecoded.startsWith('/\\')) {
            return null;
        }
        const origin = typeof window !== 'undefined' && typeof window.location?.origin === 'string' && window.location.origin !== '' && window.location.origin !== 'null'
            ? window.location.origin
            : null;
        let hasCrossOriginBase = false;
        if (origin && typeof document !== 'undefined' && typeof document.baseURI === 'string' && document.baseURI !== '') {
            try {
                hasCrossOriginBase = new URL(document.baseURI, origin).origin !== origin;
            } catch {
                hasCrossOriginBase = true;
            }
        }
        if (trimmed.startsWith('/')) {
            if (!origin) {
                return trimmed;
            }
            try {
                const parsed = new URL(trimmed, origin);
                if (parsed.origin !== origin) {
                    return null;
                }
                return hasCrossOriginBase ? parsed.href : (parsed.pathname + parsed.search + parsed.hash);
            } catch {
                return null;
            }
        }
        if (!origin) {
            return null;
        }
        try {
            const parsed = new URL(trimmed, origin);
            if ((parsed.protocol !== 'http:' && parsed.protocol !== 'https:') || parsed.origin !== origin) {
                return null;
            }
            if (/^https?:/i.test(compactDecoded) && !this.isValidHttpUrlParts(trimmed, decoded, compactDecoded, parsed.protocol.slice(0, -1).toLowerCase())) {
                return null;
            }
            return hasCrossOriginBase ? parsed.href : (parsed.pathname + parsed.search + parsed.hash);
        } catch {
            return null;
        }
    }

    isValidHttpUrlParts(cleaned, decoded, normalized, scheme) {
        if (
            !/^https?:\/\/([^/?#\\\x00-\x20\x7F<>"'`{}|^]+)(?:[/?#]|$)/i.test(cleaned)
            || !/^https?:\/\/[^/?#\\]+(?:[/?#]|$)/i.test(normalized)
            || !normalized.toLowerCase().startsWith(`${scheme}://`)
        ) {
            return false;
        }
        const decodedMatch = decoded.match(/^https?:\/\/([^/?#\\\x00-\x20\x7F<>"'`{}|^]+)(?:[/?#]|$)/i);
        if (!decodedMatch) {
            return false;
        }
        const authority = decodedMatch[1];
        const atPos = authority.lastIndexOf('@');
        const hostPort = atPos !== -1 ? authority.slice(atPos + 1) : authority;
        return this.isValidHttpHostPort(hostPort);
    }

    isValidHttpHostPort(hostPort) {
        if (!hostPort || hostPort.startsWith(':')) {
            return false;
        }
        if (hostPort.startsWith('[')) {
            const ipv6Match = hostPort.match(/^\[([0-9a-fA-F:]{2,45})\](?::(\d{1,5}))?$/);
            if (!ipv6Match || !ipv6Match[1].includes(':')) {
                return false;
            }
            if (ipv6Match[2] !== undefined) {
                const port = Number(ipv6Match[2]);
                return port >= 1 && port <= 65535;
            }
            return true;
        }
        const hostMatch = hostPort.match(/^([^:[\]]+)(?::(\d{1,5}))?$/);
        if (!hostMatch || hostMatch[1] === '.' || hostMatch[1] === '..') {
            return false;
        }
        if (hostMatch[2] !== undefined) {
            const port = Number(hostMatch[2]);
            return port >= 1 && port <= 65535;
        }
        return true;
    }

    isSafeUrl(raw, { allowRelative = true, allowMailtoTel = true, allowFragmentOnly = true } = {}) {
        const rawStr = String(raw ?? '');
        if (/[\x00-\x1F\x7F]/.test(rawStr)) {
            return false;
        }
        const cleaned = rawStr.trim();
        if (cleaned === '') {
            return true;
        }
        if (cleaned.startsWith('#') || cleaned.startsWith('?')) {
            return allowRelative && allowFragmentOnly;
        }
        const decoded = this.decodeHtmlEntitiesForUrl(cleaned);
        const normalized = decoded.replace(/[\x00-\x20\x7F]+/g, '');
        if (normalized.startsWith('#') || normalized.startsWith('?')) {
            return allowRelative && allowFragmentOnly && (cleaned.startsWith('#') || cleaned.startsWith('?'));
        }
        if (normalized.startsWith('//') || normalized.startsWith('\\') || normalized.startsWith('/\\')) {
            return false;
        }
        if (normalized.startsWith('/')) {
            return allowRelative && cleaned.startsWith('/');
        }
        const firstDelim = normalized.search(/[/?#]/);
        const prefix = firstDelim === -1 ? normalized : normalized.slice(0, firstDelim);
        if (!prefix.includes(':')) {
            const rawFirstDelim = cleaned.search(/[/?#]/);
            const rawPrefix = rawFirstDelim === -1 ? cleaned : cleaned.slice(0, rawFirstDelim);
            return allowRelative && !prefix.includes('\\') && !rawPrefix.includes(':') && !rawPrefix.includes('\\');
        }
        const schemeMatch = prefix.match(/^([a-z][a-z0-9+.-]*):/i);
        if (!schemeMatch) {
            return false;
        }
        const scheme = schemeMatch[1].toLowerCase();
        if (scheme === 'http' || scheme === 'https') {
            return this.isValidHttpUrlParts(cleaned, decoded, normalized, scheme);
        }
        if (allowMailtoTel && (scheme === 'mailto' || scheme === 'tel')) {
            return /^(?:mailto|tel):/i.test(cleaned);
        }
        return false;
    }

    parseScheduleDate(raw, endOfDayIfDateOnly = false) {
        if (raw === null || raw === undefined) {
            return null;
        }
        const str = String(raw).trim();
        if (str === '') {
            return null;
        }
        const isoMatch = str.match(/^(\d{4})-(\d{2})-(\d{2})(?:[T ](\d{2}):(\d{2})(?::(\d{2})(?:\.(\d{1,6}))?)?(Z|[+-](\d{2}):(\d{2}))?)?$/);
        if (!isoMatch) {
            return null;
        }
        const y = Number(isoMatch[1]);
        const m = Number(isoMatch[2]);
        const d = Number(isoMatch[3]);
        const isDateOnly = isoMatch[4] === undefined;
        const h = isDateOnly ? (endOfDayIfDateOnly ? 23 : 0) : Number(isoMatch[4]);
        const min = isDateOnly ? (endOfDayIfDateOnly ? 59 : 0) : Number(isoMatch[5]);
        const sec = isDateOnly ? (endOfDayIfDateOnly ? 59 : 0) : (isoMatch[6] !== undefined ? Number(isoMatch[6]) : 0);
        const ms = isDateOnly ? (endOfDayIfDateOnly ? 999 : 0) : (isoMatch[7] !== undefined ? Number(isoMatch[7].padEnd(3, '0').slice(0, 3)) : 0);
        if (m < 1 || m > 12 || d < 1 || d > 31 || h > 23 || min > 59 || sec > 59) {
            return null;
        }
        const calCheck = new Date(Date.UTC(y, m - 1, d));
        if (calCheck.getUTCFullYear() !== y || calCheck.getUTCMonth() !== m - 1 || calCheck.getUTCDate() !== d) {
            return null;
        }
        const tz = isoMatch[8];
        if (tz !== undefined) {
            if (tz !== 'Z') {
                const tzH = Number(isoMatch[9]);
                const tzM = Number(isoMatch[10]);
                if (tzH > 23 || tzM > 59) {
                    return null;
                }
            }
            const dt = new Date(str.replace(' ', 'T'));
            return Number.isNaN(dt.getTime()) ? null : dt;
        }
        return new Date(y, m - 1, d, h, min, sec, ms);
    }

    toDateTimeLocalValue(raw, endOfDayIfDateOnly = false) {
        const dt = this.parseScheduleDate(raw, endOfDayIfDateOnly);
        if (!dt) {
            return '';
        }
        const pad = (n) => String(n).padStart(2, '0');
        return `${dt.getFullYear()}-${pad(dt.getMonth() + 1)}-${pad(dt.getDate())}T${pad(dt.getHours())}:${pad(dt.getMinutes())}`;
    }

    sanitizeSvg(raw) {
        if (typeof raw !== 'string') {
            return '';
        }
        const trimmed = raw.trim();
        if (trimmed === '' || trimmed.length > 65536 || typeof DOMParser !== 'function' || typeof XMLSerializer !== 'function') {
            return '';
        }
        try {
            const SVG_NS = 'http://www.w3.org/2000/svg';
            const doc = new DOMParser().parseFromString(trimmed, 'image/svg+xml');
            if (doc.querySelector('parsererror')) {
                return '';
            }
            const root = doc.documentElement;
            if (!root || root.prefix || (root.localName || root.tagName).toLowerCase() !== 'svg' || root.namespaceURI !== SVG_NS) {
                return '';
            }
            const cleanDoc = new DOMParser().parseFromString('<svg xmlns="http://www.w3.org/2000/svg"/>', 'image/svg+xml');
            const cleanRoot = cleanDoc.documentElement;
            if (!cleanRoot) {
                return '';
            }
            const idPrefix = `lmbsvg_${++globalSvgIdCounter}_`;
            let elementCount = 0;

            const copySafeAttributes = (sourceEl, targetEl, isRoot) => {
                const seenAttrs = new Set();
                Array.from(sourceEl.attributes).forEach((attr) => {
                    const attrName = attr.name.toLowerCase();
                    if (
                        attr.namespaceURI !== null
                        || attrName === 'xmlns'
                        || attrName.startsWith('xmlns:')
                        || attrName === 'aria-hidden'
                        || attrName.startsWith('on')
                        || (isRoot && (attrName === 'width' || attrName === 'height'))
                        || (!isRoot && attrName === 'viewbox')
                        || seenAttrs.has(attrName)
                    ) {
                        return;
                    }
                    if (!Object.hasOwn(SAFE_SVG_ATTRS, attrName)) {
                        return;
                    }
                    const attrVal = String(attr.value || '').trim();
                    if (attrVal.includes('\\')) {
                        return;
                    }
                    const compact = attrVal.replace(/[\x00-\x20\x7F]+/g, '').toLowerCase();
                    if (
                        compact.includes('javascript:')
                        || compact.includes('vbscript:')
                        || compact.includes('data:')
                        || compact.includes('expression(')
                        || compact.includes('image-set(')
                        || compact.includes('cross-fade(')
                        || compact.includes('element(')
                        || compact.includes('src(')
                        || compact.includes('@import')
                    ) {
                        return;
                    }
                    const canonicalName = SAFE_SVG_ATTRS[attrName];
                    if (attrName === 'viewbox') {
                        const vbParts = attrVal.split(/[\s,]+/).filter(Boolean);
                        if (vbParts.length !== 4) {
                            return;
                        }
                        const vbNums = vbParts.map(Number);
                        if (vbNums.some((n) => !Number.isFinite(n) || Math.abs(n) > 1000000) || vbNums[2] <= 0 || vbNums[3] <= 0) {
                            return;
                        }
                        seenAttrs.add(attrName);
                        targetEl.setAttribute(canonicalName, vbNums.join(' '));
                        return;
                    }
                    if (attrName === 'id') {
                        if (!/^[a-zA-Z0-9_-]{1,64}$/.test(attrVal)) {
                            return;
                        }
                        seenAttrs.add(attrName);
                        targetEl.setAttribute(canonicalName, idPrefix + attrVal);
                        return;
                    }
                    if (attrName === 'clip-path' || attrName === 'mask') {
                        if (attrVal.toLowerCase() === 'none') {
                            seenAttrs.add(attrName);
                            targetEl.setAttribute(canonicalName, 'none');
                            return;
                        }
                        const matchRef = attrVal.match(/^url\(#([a-zA-Z0-9_-]{1,64})\)$/i);
                        if (!matchRef) {
                            return;
                        }
                        seenAttrs.add(attrName);
                        targetEl.setAttribute(canonicalName, `url(#${idPrefix}${matchRef[1]})`);
                        return;
                    }
                    if (compact.includes('url(')) {
                        if (attrName !== 'fill' && attrName !== 'stroke') {
                            return;
                        }
                        const matchRef = attrVal.match(/^url\(#([a-zA-Z0-9_-]{1,64})\)$/i);
                        if (!matchRef) {
                            return;
                        }
                        seenAttrs.add(attrName);
                        targetEl.setAttribute(canonicalName, `url(#${idPrefix}${matchRef[1]})`);
                        return;
                    }
                    seenAttrs.add(attrName);
                    targetEl.setAttribute(canonicalName, attrVal);
                });
            };

            const copyChildren = (sourceParent, targetParent, depth) => {
                if (depth >= MAX_SVG_DOM_DEPTH || elementCount >= MAX_SVG_DOM_ELEMENTS) {
                    return;
                }
                Array.from(sourceParent.childNodes).forEach((child) => {
                    if (elementCount >= MAX_SVG_DOM_ELEMENTS || child.nodeType !== 1) {
                        return;
                    }
                    if (child.prefix || child.namespaceURI !== SVG_NS) {
                        return;
                    }
                    const tagKey = (child.localName || child.tagName).toLowerCase();
                    if (!Object.hasOwn(SAFE_SVG_TAGS, tagKey)) {
                        return;
                    }
                    elementCount++;
                    const cleanChild = cleanDoc.createElementNS(SVG_NS, SAFE_SVG_TAGS[tagKey]);
                    copySafeAttributes(child, cleanChild, false);
                    copyChildren(child, cleanChild, depth + 1);
                    targetParent.appendChild(cleanChild);
                });
            };

            copySafeAttributes(root, cleanRoot, true);
            cleanRoot.setAttribute('aria-hidden', 'true');
            copyChildren(root, cleanRoot, 0);
            return new XMLSerializer().serializeToString(cleanRoot);
        } catch {
            return '';
        }
    }

    cacheSvg(name, raw) {
        if (typeof name !== 'string' || name.trim() === '') {
            return '';
        }
        const clean = this.sanitizeSvg(raw);
        if (!clean) {
            return '';
        }
        if (this.svgCache.has(name)) {
            this.svgCache.delete(name);
        } else if (this.svgCache.size >= MAX_SVG_CACHE_SIZE) {
            const oldestKey = this.svgCache.keys().next().value;
            if (oldestKey !== undefined) {
                this.svgCache.delete(oldestKey);
            }
        }
        this.svgCache.set(name, clean);
        return clean;
    }

    sanitizeImportedTree(rawItems, maxDepth = this.maxDepthValue, maxNodes = MAX_IMPORT_NODES, onTruncated = null) {
        if (!Array.isArray(rawItems)) {
            return [];
        }
        const seenIds = new Set();
        let nodeCount = 0;
        let notifiedTruncation = false;
        const configuredExtra = this.extraFieldsValue && typeof this.extraFieldsValue === 'object' && !Array.isArray(this.extraFieldsValue)
            ? this.extraFieldsValue
            : {};

        const sanitizePlainObject = (obj, isAttributes = false, isExtra = false) => {
            const out = {};
            if (!obj || typeof obj !== 'object' || Array.isArray(obj)) {
                return out;
            }
            let entryCount = 0;
            const maxEntries = isAttributes ? 20 : (isExtra ? 30 : 20);
            Object.entries(obj).forEach(([k, v]) => {
                if (
                    entryCount >= maxEntries
                    || typeof k !== 'string'
                    || k === ''
                    || k.length > 64
                    || FORBIDDEN_MAP_KEYS.has(k.toLowerCase())
                    || /[\x00-\x1F\x7F]/.test(k)
                ) {
                    return;
                }
                if (isAttributes) {
                    const lower = k.toLowerCase();
                    if (!SAFE_EXACT_HTML_ATTRS.has(lower) && !/^(?:data|aria)-[a-z0-9-]{1,58}$/i.test(lower)) {
                        return;
                    }
                    if (typeof v === 'string' || typeof v === 'number' || typeof v === 'boolean') {
                        out[lower] = String(v).replace(/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]+/g, '').slice(0, 512);
                        entryCount++;
                    }
                    return;
                }
                const configuredDef = isExtra && Object.hasOwn(configuredExtra, k) ? configuredExtra[k] : null;
                const configuredType = configuredDef?.type || null;
                const isUrlField = isExtra && (k === 'bannerUrl' || k === 'bannerImage' || configuredType === 'url' || configuredType === 'image');
                const isColorField = isExtra && configuredType === 'color';
                const isSelectField = isExtra && configuredType === 'select' && configuredDef?.options && typeof configuredDef.options === 'object';

                if (typeof v === 'boolean' || typeof v === 'number') {
                    if (typeof v === 'number' && !Number.isFinite(v)) {
                        return;
                    }
                    if (isUrlField || isColorField) {
                        return;
                    }
                    if (isSelectField) {
                        if (typeof v === 'number' && Number.isInteger(v) && Object.hasOwn(configuredDef.options, String(v))) {
                            out[k] = String(v);
                            entryCount++;
                        }
                        return;
                    }
                    out[k] = v;
                    entryCount++;
                } else if (typeof v === 'string') {
                    if (isUrlField) {
                        if (/[\x00-\x1F\x7F]/.test(v)) {
                            return;
                        }
                        const trimmedUrl = v.trim();
                        if (trimmedUrl !== '') {
                            const isImageField = k === 'bannerImage' || configuredType === 'image';
                            const safe = this.isSafeUrl(trimmedUrl, {
                                allowRelative: true,
                                allowMailtoTel: !isImageField,
                                allowFragmentOnly: !isImageField,
                            });
                            if (!safe) {
                                return;
                            }
                        }
                        out[k] = trimmedUrl.slice(0, 2048);
                        entryCount++;
                        return;
                    }
                    if (isColorField) {
                        const trimmedColor = v.trim();
                        if (trimmedColor === '' || /^#([0-9a-fA-F]{3}|[0-9a-fA-F]{4}|[0-9a-fA-F]{6}|[0-9a-fA-F]{8})$/.test(trimmedColor)) {
                            out[k] = trimmedColor;
                            entryCount++;
                        }
                        return;
                    }
                    if (isSelectField) {
                        if (v === '' || Object.hasOwn(configuredDef.options, v)) {
                            out[k] = v;
                            entryCount++;
                        }
                        return;
                    }
                    const cleaned = isExtra
                        ? v.replace(/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]+/g, '')
                        : v.replace(/[\x00-\x1F\x7F]+/g, '');
                    const maxLen = isExtra ? 4096 : 255;
                    out[k] = cleaned.slice(0, maxLen);
                    entryCount++;
                }
            });
            return out;
        };

        const sanitizeScheduleBoundary = (val) => {
            if (typeof val !== 'string') {
                return null;
            }
            const trimmed = val.trim().slice(0, 64);
            if (trimmed === '' || !/^\d{4}-\d{2}-\d{2}(?:[T ]\d{2}:\d{2}(?::\d{2}(?:\.\d{1,6})?)?(?:Z|[+-]\d{2}:\d{2})?)?$/.test(trimmed)) {
                return null;
            }
            return this.parseScheduleDate(trimmed) ? trimmed : null;
        };

        const sanitizeList = (list, depth) => {
            const result = [];
            for (const raw of list) {
                if (nodeCount >= maxNodes) {
                    if (!notifiedTruncation && typeof onTruncated === 'function') {
                        notifiedTruncation = true;
                        onTruncated();
                    }
                    break;
                }
                if (!raw || typeof raw !== 'object' || Array.isArray(raw)) {
                    continue;
                }
                nodeCount++;
                const rawType = typeof raw.type === 'string' && /^[a-zA-Z0-9_-]{1,64}$/.test(raw.type) ? raw.type : 'custom';
                const rawIdStr = typeof raw.id === 'string' || typeof raw.id === 'number' ? String(raw.id) : '';
                let id = rawIdStr !== '' && /^[a-zA-Z0-9_.:-]{1,100}$/.test(rawIdStr) ? rawIdStr : this.generateId();
                if (seenIds.has(id)) {
                    id = this.generateId();
                }
                seenIds.add(id);

                const rawUrl = typeof raw.url === 'string' || typeof raw.url === 'number' ? String(raw.url).trim().slice(0, 2048) : '';
                const safeUrl = rawUrl !== '' && this.isSafeUrl(rawUrl) ? rawUrl : '';
                const rawTarget = typeof raw.target === 'string' ? raw.target : '_self';
                const rawVariant = typeof raw.badgeVariant === 'string' ? raw.badgeVariant : 'new';
                const rawColor = typeof raw.badgeColor === 'string' ? raw.badgeColor.trim() : '';
                const safeColor = /^#([0-9a-fA-F]{3}|[0-9a-fA-F]{4}|[0-9a-fA-F]{6}|[0-9a-fA-F]{8})$/.test(rawColor) ? rawColor : null;
                const roles = Array.isArray(raw.roles)
                    ? raw.roles.map((r) => String(r || '').trim().toUpperCase()).filter((r) => /^[A-Z][A-Z0-9_]{1,63}$/.test(r)).slice(0, 20)
                    : [];

                const rawCss = typeof raw.cssClass === 'string' ? raw.cssClass.trim().slice(0, 255) : '';
                const safeCss = rawCss !== '' && /^[a-zA-Z0-9_\- :\/\[\]]+$/.test(rawCss) ? rawCss : '';

                const rawIcon = typeof raw.icon === 'string' ? raw.icon.trim().slice(0, 100) : '';
                const safeIcon = rawIcon !== '' && !rawIcon.includes('..') && /^[a-zA-Z0-9:_\- \.]+$/.test(rawIcon) ? rawIcon : null;

                let safeFrom = sanitizeScheduleBoundary(raw.visibleFrom);
                let safeUntil = sanitizeScheduleBoundary(raw.visibleUntil);
                if (safeFrom && safeUntil) {
                    const fromDate = this.parseScheduleDate(safeFrom);
                    const untilDate = this.parseScheduleDate(safeUntil, true);
                    if (fromDate && untilDate && fromDate > untilDate) {
                        safeUntil = null;
                    }
                }

                let safeLabel = '';
                if (rawType !== 'divider') {
                    const candidateLabel = String(raw.label ?? '').replace(/[\x00-\x1F\x7F]+/g, '').slice(0, 255);
                    if (candidateLabel.trim() !== '') {
                        safeLabel = candidateLabel;
                    } else {
                        safeLabel = rawType === 'heading'
                            ? this.t('type_heading', 'Bölüm Başlığı')
                            : this.t('type_custom', 'Yeni Bağlantı');
                    }
                }

                const rawRoute = typeof raw.route === 'string' ? raw.route.trim().slice(0, 128) : '';
                const safeRoute = rawRoute !== '' && /^[a-zA-Z0-9_.\-:]{1,128}$/.test(rawRoute) ? rawRoute : null;
                const rawEntityId = (typeof raw.entityId === 'string' || (typeof raw.entityId === 'number' && Number.isFinite(raw.entityId)))
                    ? String(raw.entityId).replace(/[\x00-\x1F\x7F]+/g, '').slice(0, 128)
                    : '';
                const rawBadge = typeof raw.badge === 'string' || typeof raw.badge === 'number'
                    ? String(raw.badge).replace(/[\x00-\x1F\x7F]+/g, '').trim().slice(0, 64)
                    : '';

                const children = rawType !== 'divider' && depth < maxDepth && Array.isArray(raw.children)
                    ? sanitizeList(raw.children, depth + 1)
                    : [];

                result.push({
                    id,
                    type: rawType,
                    entityId: rawEntityId !== '' ? rawEntityId : null,
                    label: safeLabel,
                    url: rawType === 'divider' || rawType === 'heading' ? '' : safeUrl,
                    route: safeRoute,
                    routeParams: sanitizePlainObject(raw.routeParams, false, false),
                    target: ALLOWED_TARGETS.has(rawTarget) ? rawTarget : '_self',
                    icon: safeIcon,
                    badge: rawBadge !== '' ? rawBadge : null,
                    badgeVariant: ALLOWED_BADGE_VARIANTS.has(rawVariant) ? rawVariant : 'new',
                    badgeColor: safeColor,
                    cssClass: safeCss,
                    visible: raw.visible === undefined ? true : Boolean(raw.visible),
                    visibleFrom: safeFrom,
                    visibleUntil: safeUntil,
                    hideOnMobile: Boolean(raw.hideOnMobile),
                    hideOnDesktop: Boolean(raw.hideOnDesktop),
                    syncLabel: Boolean(raw.syncLabel),
                    syncBadge: Boolean(raw.syncBadge),
                    dynamic: Boolean(raw.dynamic),
                    visibilityExpression: typeof raw.visibilityExpression === 'string'
                        ? (raw.visibilityExpression.replace(/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]+/g, '').trim().slice(0, 255) || null)
                        : null,
                    roles,
                    attributes: sanitizePlainObject(raw.attributes, true, false),
                    extra: sanitizePlainObject(raw.extra, false, true),
                    children,
                });
            }
            return result;
        };

        return sanitizeList(rawItems, 1);
    }

    showToast(msg) {
        if (!this.element.isConnected || !this.hasToastTarget) {
            return;
        }
        this.toastTarget.textContent = msg;
        this.toastTarget.classList.add('is-open');
        clearTimeout(this.toastTimer);
        this.toastTimer = setTimeout(() => {
            if (this.element.isConnected && this.hasToastTarget) {
                this.toastTarget.classList.remove('is-open');
            }
        }, 2400);
    }

    escapeHtml(s) {
        return String(s ?? '').replace(/[&<>"']/g, (m) => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[m]));
    }

    escapeAttr(s) {
        return this.escapeHtml(s);
    }

    escapeSelector(value) {
        const str = String(value);
        if (typeof CSS !== 'undefined' && typeof CSS.escape === 'function') {
            return CSS.escape(str);
        }
        return str.replace(/[^a-zA-Z0-9_-]/g, '\\$&');
    }

    svgIcon(name, size = 14) {
        const body = (Object.hasOwn(UI_PATHS, name) ? UI_PATHS[name] : null)
            || (Object.hasOwn(ICON_PATHS, name) ? ICON_PATHS[name] : '')
            || '';
        return `<svg class="lmb-icon" width="${size}" height="${size}" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">${body}</svg>`;
    }

    sanitizeColor(color) {
        const raw = String(color || '').trim();
        return /^#([0-9a-fA-F]{3}|[0-9a-fA-F]{4}|[0-9a-fA-F]{6}|[0-9a-fA-F]{8})$/.test(raw) ? raw : '#4f46e5';
    }

    toHexColorInputValue(color) {
        const safe = this.sanitizeColor(color);
        if (safe.length === 4 || safe.length === 5) {
            return `#${safe[1]}${safe[1]}${safe[2]}${safe[2]}${safe[3]}${safe[3]}`;
        }
        return safe.length >= 7 ? safe.slice(0, 7) : '#4f46e5';
    }
}
