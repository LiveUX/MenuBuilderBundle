import assert from 'node:assert/strict';
import fs from 'node:fs';
import path from 'node:path';
import test from 'node:test';
import { fileURLToPath } from 'node:url';

const __dirname = path.dirname(fileURLToPath(import.meta.url));
const controllerPath = path.resolve(__dirname, '../../assets/controllers/menu_builder_controller.js');
const cssPath = path.resolve(__dirname, '../../assets/styles/menu_builder.css');
const demoHtmlPath = path.resolve(__dirname, '../../demo/index.html');
const sourceCode = fs.readFileSync(controllerPath, 'utf8');
const cssCode = fs.readFileSync(cssPath, 'utf8');
const demoHtml = fs.readFileSync(demoHtmlPath, 'utf8');

test('Stimulus controller contains zero jQuery, eval/Function, or javascript: URI sinks', () => {
    assert.equal(/\bjQuery\b|\$\s*\(/.test(sourceCode), false, 'Must have zero jQuery usage');
    assert.equal(/\beval\s*\(|new\s+Function\s*\(/.test(sourceCode), false, 'Must not use eval or Function constructor');
    assert.equal(/document\.write\s*\(/.test(sourceCode), false, 'Must not use document.write');
    assert.equal(/href\s*=\s*["']javascript:/i.test(sourceCode), false, 'Must not embed javascript: hrefs');
});

test('All dynamic attribute querySelectors use escapeSelector()', () => {
    const rawInterpolatedSelectors = sourceCode.match(/querySelector(?:All)?\(`[^`]*\$\{(?!this\.escapeSelector\(|safeKey\b)[^}]+\}[^`]*`\)/g);
    assert.equal(rawInterpolatedSelectors, null, `Found unescaped dynamic selector: ${rawInterpolatedSelectors}`);
});

test('Lifecycle disconnect cleans up all listeners, timers, rAF, and AbortControllers', () => {
    assert.match(sourceCode, /removeEventListener\('keydown'/);
    assert.match(sourceCode, /removeEventListener\('beforeunload'/);
    assert.match(sourceCode, /removeEventListener\('blur'/);
    assert.match(sourceCode, /removeEventListener\('scroll'/);
    assert.match(sourceCode, /removeEventListener\('resize'/);
    assert.match(sourceCode, /removeEventListener\('contextmenu'/);
    assert.match(sourceCode, /removeEventListener\('pointermove'/);
    assert.match(sourceCode, /removeEventListener\('pointerup'/);
    assert.match(sourceCode, /removeEventListener\('pointercancel'/);
    assert.match(sourceCode, /cancelAnimationFrame\(this\.dragRafId\)/);
    assert.match(sourceCode, /cancelAnimationFrame\(this\.autoScrollRafId\)/);
    assert.match(sourceCode, /cancelAnimationFrame\(this\.focusRafId\)/);
    assert.match(sourceCode, /this\.stopAutoScroll\(\)/);
    assert.match(sourceCode, /clearTimeout\(this\.toastTimer\)/);
    assert.match(sourceCode, /clearTimeout\(this\.highlightTimer\)/);
    assert.match(sourceCode, /clearTimeout\(this\.filterTimer\)/);
    assert.match(sourceCode, /clearTimeout\(this\.draftSyncTimer\)/);
    assert.match(sourceCode, /this\.localeAbortController\.abort\(\)/);
    assert.match(sourceCode, /this\.revisionsAbortController\.abort\(\)/);
    assert.match(sourceCode, /this\.activeAbortControllers\.forEach/);
});

test('Color sanitizer blocks CSS style attribute breakout and invalid hex lengths', () => {
    const sanitizeColor = (color) => {
        const raw = String(color || '').trim();
        return /^#([0-9a-fA-F]{3}|[0-9a-fA-F]{4}|[0-9a-fA-F]{6}|[0-9a-fA-F]{8})$/.test(raw) ? raw : '#4f46e5';
    };

    assert.equal(sanitizeColor('#10b981'), '#10b981');
    assert.equal(sanitizeColor('#fff'), '#fff');
    assert.equal(sanitizeColor('#1234'), '#1234');
    assert.equal(sanitizeColor('#10b981ff'), '#10b981ff');
    assert.equal(sanitizeColor('#12345'), '#4f46e5');
    assert.equal(sanitizeColor('#1234567'), '#4f46e5');
    assert.equal(sanitizeColor('red; background-image:url(javascript:alert(1))'), '#4f46e5');
    assert.equal(sanitizeColor('" onload="alert(1)'), '#4f46e5');
    assert.match(sourceCode, /\^#\(\[0-9a-fA-F\]\{3\}\|\[0-9a-fA-F\]\{4\}\|\[0-9a-fA-F\]\{6\}\|\[0-9a-fA-F\]\{8\}\)\$/);
});

test('Multi-instance keyboard isolation and crypto.randomUUID are enforced', () => {
    assert.match(sourceCode, /this\.element\.contains\(activeEl\)/);
    assert.match(sourceCode, /crypto\.randomUUID/);
});

test('Standalone demo/index.html script contains zero jQuery, eval, or unsafe sinks', () => {
    const scriptMatch = demoHtml.match(/<script>([\s\S]*?)<\/script>/i);
    assert.ok(scriptMatch, 'demo/index.html must contain inline script');
    const demoScript = scriptMatch[1];
    assert.equal(/\bjQuery\b|\$\s*\(/.test(demoScript), false);
    assert.equal(/\beval\s*\(|new\s+Function\s*\(/.test(demoScript), false);
    assert.equal(/document\.write\s*\(/.test(demoScript), false);
});

test('Save mutex, optimistic locking, URL allowlist, SVG sanitizer, and import sanitizer are enforced', () => {
    assert.match(sourceCode, /if\s*\(\s*this\.isSaving\s*\|\|\s*this\.isManagingMenu\s*\)\s*\{\s*return;\s*\}/);
    assert.match(sourceCode, /this\.isSaving\s*=\s*true/);
    assert.match(sourceCode, /this\.isSaving\s*=\s*false/);
    assert.match(sourceCode, /expectedVersion:\s*this\.versionValue/);
    assert.match(sourceCode, /response\.status\s*===\s*409/);
    assert.match(sourceCode, /isSafeUrl\(/);
    assert.match(sourceCode, /sanitizeSvg\(/);
    assert.match(sourceCode, /cacheSvg\(/);
    assert.match(sourceCode, /sanitizeImportedTree\(/);
    assert.match(sourceCode, /FORBIDDEN_MAP_KEYS/);
    assert.match(sourceCode, /MAX_SVG_CACHE_SIZE/);
    assert.match(sourceCode, /MAX_IMPORT_FILE_BYTES/);
    assert.match(sourceCode, /Object\.hasOwn\(ICON_PATHS,/);
    assert.match(sourceCode, /buildTreeIndex\(/);
});

test('Enterprise UX features (Move, Bulk, Drafts, Broken Links, Preview, Revisions, SVG Icons) are present', () => {
    assert.match(sourceCode, /startMoveMode\(/);
    assert.match(sourceCode, /openMoveModal\(/);
    assert.match(sourceCode, /toggleCompact\(/);
    assert.match(sourceCode, /toggleSelectMode\(/);
    assert.match(sourceCode, /applyBulkAction\(/);
    assert.match(sourceCode, /cleanBrokenItems\(/);
    assert.match(sourceCode, /persistLocalDraft\(/);
    assert.match(sourceCode, /openPreviewModal\(/);
    assert.match(sourceCode, /openRevisionsModal\(/);
    assert.match(sourceCode, /exportJson\(/);
    assert.match(sourceCode, /handleImportJson\(/);
    assert.match(sourceCode, /updateAutoScroll\(/);
    assert.match(sourceCode, /computeCombinedFilter\(/);
    assert.equal(/\bcomputeSearchFilter\s*\(/.test(sourceCode), false, 'Dead computeSearchFilter must stay removed');
    assert.match(sourceCode, /showMobileTree\(/);
    assert.match(sourceCode, /svgIcon\(/);
    assert.match(sourceCode, /isFirst\s*\?\s*'disabled'\s*:\s*''/);
    assert.match(sourceCode, /isLast\s*\?\s*'disabled'\s*:\s*''/);
});

test('Next-level UX features (Source count pill, In-Menu, Subtree, Dynamic, Icon Picker, Draft, Clone, Diff, Shortcuts) are present', () => {
    assert.match(sourceCode, /data-source-count="/);
    assert.match(sourceCode, /getInMenuEntitySet\(/);
    assert.match(sourceCode, /addSubtreeFromSource\(/);
    assert.match(sourceCode, /addDynamicRootFromSource\(/);
    assert.match(sourceCode, /detachDynamicNode\(/);
    assert.match(sourceCode, /addHeading\(/);
    assert.match(sourceCode, /addDivider\(/);
    assert.match(sourceCode, /computeDuplicateKeys\(/);
    assert.match(sourceCode, /syncStaleLabels\(/);
    assert.match(sourceCode, /renderIconPickerPopoverHTML\(/);
    assert.match(sourceCode, /saveDraft\(/);
    assert.match(sourceCode, /discardServerDraft\(/);
    assert.match(sourceCode, /openCloneModal\(/);
    assert.match(sourceCode, /computeTreeDiff\(/);
    assert.match(sourceCode, /e\.key\.toLowerCase\(\)\s*===\s*'s'/);
    assert.match(sourceCode, /e\.key\s*===\s*'\/'/);
    assert.match(sourceCode, /useServerIconPicker\(/);
    assert.match(sourceCode, /fetchIcons\(/);
    assert.match(sourceCode, /warmServerIcon\(/);
    assert.match(sourceCode, /lockServerIcon\(/);
    assert.match(sourceCode, /data-icon-auto-lock/);
    assert.match(sourceCode, /clearTimeout\(this\.iconSearchTimer\)/);
    assert.match(sourceCode, /this\.iconAbortController\.abort\(\)/);
});

test('Pro UX features (Insert Target, Context Menu, A-Z Sort, Filter Pills, Locales, Mega/Sim Preview, Diff Details) are present', () => {
    assert.match(sourceCode, /insertNodes\(/);
    assert.match(sourceCode, /renderInsertTargetOptions\(/);
    assert.match(sourceCode, /openContextMenu\(/);
    assert.match(sourceCode, /addChildNode\(/);
    assert.match(sourceCode, /addSiblingAfter\(/);
    assert.match(sourceCode, /sortNodeChildren\(/);
    assert.match(sourceCode, /sortRootAz\(/);
    assert.match(sourceCode, /renderFilterPills\(/);
    assert.match(sourceCode, /computeCombinedFilter\(/);
    assert.match(sourceCode, /renderLocaleBar\(/);
    assert.match(sourceCode, /renderLocaleCopyBanner\(/);
    assert.match(sourceCode, /switchLocale\(/);
    assert.match(sourceCode, /renderBadgeHTML\(/);
    assert.match(sourceCode, /removeEventListener\('click'/);
    assert.match(sourceCode, /data-preview-preset/);
    assert.match(sourceCode, /data-preview-role/);
    assert.match(sourceCode, /data-preview-date/);
    assert.match(sourceCode, /data-toggle-rev-diff/);
});

test('Round 9 JS & CSS adversarial fixes: array-expando normalization, custom roles, SVG sandbox, form flush & CSS cascade', () => {
    // 1. PHP [] -> JS Array expando protection & normalization
    assert.match(sourceCode, /normalizeNodeMaps\(/);
    assert.match(sourceCode, /!Array\.isArray\(ctx\.node\.extra\)/);
    assert.match(sourceCode, /!Array\.isArray\(ctx\.node\.attributes\)/);
    assert.match(sourceCode, /Object\.hasOwn\(extra,\s*fieldName\)/);

    // 2. Custom roles mode stays open across renderTree
    assert.match(sourceCode, /this\.customRolesModeForId/);

    // 3. Hardened client-side SVG sanitizer (namespace check, id prefix, no class, blocks image-set/backslash)
    assert.equal(/'class'/.test(sourceCode.slice(0, 900)), false, 'SAFE_SVG_ATTRS must not allow class attribute');
    assert.match(sourceCode, /http:\/\/www\.w3\.org\/2000\/svg/);
    assert.match(sourceCode, /image-set\(/);
    assert.match(sourceCode, /cross-fade\(/);
    assert.match(sourceCode, /lmbsvg_/);

    // 4. Form mode submit flush + Enter guard + relative URL inputmode (no type="url" blocking /uploads/...)
    assert.match(sourceCode, /addEventListener\('submit',\s*this\.boundFormSubmit,\s*true\)/);
    assert.match(sourceCode, /removeEventListener\('submit',\s*this\.boundFormSubmit,\s*true\)/);
    assert.equal(/type="url"/.test(sourceCode), false, 'Must use type="text" inputmode="url" so relative paths pass form validation');

    // 5. Unified source meta updater (never falls back to "20+" text) & server node cap separation
    assert.match(sourceCode, /updateSourceMeta\(/);
    assert.match(sourceCode, /MAX_SERVER_NODES/);
    assert.match(sourceCode, /resetTransientUiState\(/);
    assert.match(sourceCode, /Object\.create\(null\)/);

    // 6. CSS cascade & contrast hardening
    const darkModeIdx = cssCode.indexOf('[data-bs-theme="dark"] .lmb-root');
    const bootstrapSkinIdx = cssCode.indexOf('.lmb-root[data-lmb-skin="bootstrap5"]');
    assert.ok(darkModeIdx > 0 && bootstrapSkinIdx > darkModeIdx, 'Skin overrides must appear after dark-mode base rules');
    assert.match(cssCode, /\.lmb-node-card\.is-hidden-item\s+\.lmb-node-title/);
    assert.match(cssCode, /\.lmb-input\.is-invalid/);
    assert.equal(/--lmb-bg\s*:/.test(cssCode), false, 'Dead --lmb-bg variable must stay removed');
});

test('Round 10 static security, touch-drag, in-place editors, contrast, RTL & demo dark-mode guards', () => {
    // 1. Clean-DOM SVG sanitizer rebuild + module-level counter + no nested svg child tag
    assert.match(sourceCode, /let\s+globalSvgIdCounter\s*=\s*0/);
    assert.match(sourceCode, /cleanDoc\.createElementNS\(SVG_NS,\s*SAFE_SVG_TAGS\[tagKey\]\)/);
    assert.match(sourceCode, /child\.prefix\s*\|\|\s*child\.namespaceURI\s*!==\s*SVG_NS/);
    assert.match(sourceCode, /MAX_SVG_DOM_DEPTH\s*=\s*24/);
    assert.match(sourceCode, /MAX_SVG_DOM_ELEMENTS\s*=\s*500/);

    // 2. Touch drag closes inline editor in place without detaching drag handle
    assert.match(sourceCode, /this\.treeRootTarget\.querySelector\('\.lmb-node-editor'\)\?\.remove\(\)/);

    // 3. In-place slots for schedule & custom roles + Escape cross-instance & modal priority guards
    assert.match(sourceCode, /data-schedule-slot/);
    assert.match(sourceCode, /data-roles-slot/);
    assert.match(sourceCode, /handleModalTabTrap\(/);
    assert.match(sourceCode, /liveux_mb_draft:\$\{this\.codeValue\}:\$\{this\.localeValue\s*\|\|\s*'global'\}/);
    assert.match(sourceCode, /getContrastTextColor\(/);
    assert.match(sourceCode, /BUILTIN_MEGA_EXTRA_KEYS/);

    // 4. CSS contrast, dark minimal --lmb-on-primary, mobile Select-mode flex-basis & RTL mirroring
    assert.match(cssCode, /--lmb-on-primary:\s*#09090b/);
    assert.match(cssCode, /\.lmb-node-main\s*\{\s*flex:\s*1 1 120px;\s*min-width:\s*0;\s*\}/);
    assert.match(cssCode, /\[dir="rtl"\]\s*\[data-node-action="indent"\]\s*svg/);
    assert.match(cssCode, /max-height:\s*calc\(100vh - 16px\);\s*overflow-y:\s*auto/);

    // 5. Demo dark mode + 6 skins scoped properly + isSafeUrl helper
    assert.match(demoHtml, /:root:not\(\[data-theme="dark"\]\)\[data-skin="linear"\]/);
    assert.match(demoHtml, /function\s+isSafeUrl\(/);
    assert.match(demoHtml, /\.lmb-node-card\.is-hidden-item\s+\.lmb-node-title/);
});

test('Round 10 live behavioral execution of Stimulus controller core logic in Node.js', async () => {
    const shimmedSource = sourceCode.replace(
        /import\s*\{\s*Controller\s*\}\s*from\s*['"]@hotwired\/stimulus['"];?/,
        'class Controller { constructor() { this.element = { isConnected: true }; } dispatch() {} }',
    );
    const moduleUrl = `data:text/javascript;base64,${Buffer.from(shimmedSource, 'utf8').toString('base64')}`;
    const { default: MenuBuilderController } = await import(moduleUrl);

    const ctrl = new MenuBuilderController();
    ctrl.codeValue = 'nav';
    ctrl.localeValue = 'en_US';
    ctrl.maxDepthValue = 4;
    ctrl.extraFieldsValue = { promoLink: { type: 'url', label: 'Promo' } };
    ctrl.translationsValue = {};

    // 1. Draft storage key uses ':' delimiter so nav + en_US != nav_en + US
    const key1 = ctrl.draftStorageKey();
    ctrl.codeValue = 'nav_en';
    ctrl.localeValue = 'US';
    const key2 = ctrl.draftStorageKey();
    assert.notEqual(key1, key2);
    assert.equal(key1, 'liveux_mb_draft:nav:en_US');

    // 2. isSafeUrl blocks XSS, protocol-relative, backslash smuggling, and control chars
    assert.equal(ctrl.isSafeUrl('https://example.com/path'), true);
    assert.equal(ctrl.isSafeUrl('/products?sort=asc'), true);
    assert.equal(ctrl.isSafeUrl('mailto:info@example.com'), true);
    assert.equal(ctrl.isSafeUrl('mailto:info@example.com', { allowMailtoTel: false }), false);
    assert.equal(ctrl.isSafeUrl('#section', { allowFragmentOnly: false }), false);
    assert.equal(ctrl.isSafeUrl('javascript:alert(1)'), false);
    assert.equal(ctrl.isSafeUrl('java\tscript:alert(1)'), false);
    assert.equal(ctrl.isSafeUrl('//evil.com/phish'), false);
    assert.equal(ctrl.isSafeUrl('\\admin'), false);
    assert.equal(ctrl.isSafeUrl('\\\\evil.com'), false);
    assert.equal(ctrl.isSafeUrl('/\\evil.com'), false);
    assert.equal(ctrl.isSafeUrl('\\/evil.com'), false);

    // Round 11: disconnect clears onkeydown, discardServerDraft sanitizes items, preview date-only visibleUntil
    assert.match(sourceCode, /this\.contextMenuTarget\.onkeydown\s*=\s*null/);
    assert.match(sourceCode, /this\.moveModalTarget\.onkeydown\s*=\s*null/);
    assert.match(sourceCode, /this\.utilityModalTarget\.onkeydown\s*=\s*null/);
    assert.match(demoHtml, /e\.pointerId\s*!==\s*dragState\.pointerId/);

    // 3. Contrast calculator picks dark text on bright hex and light text on dark hex
    assert.equal(ctrl.getContrastTextColor('#facc15'), '#000000');
    assert.equal(ctrl.getContrastTextColor('#ffffff'), '#000000');
    assert.equal(ctrl.getContrastTextColor('#4f46e5'), '#ffffff');
    assert.equal(ctrl.getContrastTextColor('#111827'), '#ffffff');

    // 4. normalizeNodeMaps converts PHP empty JSON arrays [] into plain objects {}
    const normalized = ctrl.normalizeNodeMaps([
        { id: 'n1', label: 'A', extra: [], attributes: [], routeParams: [], roles: null, children: null },
    ]);
    assert.equal(Array.isArray(normalized[0].extra), false);
    assert.equal(Array.isArray(normalized[0].attributes), false);
    assert.equal(Array.isArray(normalized[0].routeParams), false);
    assert.deepEqual(normalized[0].roles, []);
    assert.deepEqual(normalized[0].children, []);

    // 5. parseScheduleDate rejects impossible dates (Feb 30) and parses valid ISO dates
    assert.equal(ctrl.parseScheduleDate('2026-02-30'), null);
    assert.equal(ctrl.parseScheduleDate('2026-06-15T25:00'), null);
    assert.ok(ctrl.parseScheduleDate('2026-06-15T09:30') instanceof Date);

    // 6. sanitizeImportedTree preserves valid 200-char cssClass, 60-char badge, 400-char title attr
    //    AND strips invalid data-foo_bar, .. icons, inverted schedules, and >20 attributes/roles
    const longCss = 'px-4 '.repeat(40).trim(); // ~199 chars
    const longBadge = 'B'.repeat(60);
    const longTitle = 'T'.repeat(400);
    const tooManyAttrs = { title: longTitle, 'data-bad_key': '1', 'data-ok-key': 'ok', onclick: 'alert(1)' };
    for (let i = 0; i < 25; i++) {
        tooManyAttrs[`data-k-${i}`] = 'v';
    }
    const sanitized = ctrl.sanitizeImportedTree([
        {
            id: 'i1',
            type: 'custom',
            label: '   ',
            url: 'javascript:alert(1)',
            cssClass: longCss,
            badge: longBadge,
            icon: '../secret',
            visibleFrom: '2026-06-20T10:00',
            visibleUntil: '2026-06-10',
            visibilityExpression: 'x'.repeat(300),
            roles: Array.from({ length: 25 }, (_, i) => `ROLE_${i}`),
            attributes: tooManyAttrs,
            extra: { promoLink: 'javascript:alert(1)', description: 'Safe desc', __proto__: { polluted: true } },
            children: [],
        },
        {
            id: 'i2',
            type: 'custom',
            label: 'Valid',
            url: '/valid',
            visibleFrom: '2026-06-15T09:00',
            visibleUntil: '2026-06-15',
            cssClass: 'bad"class',
        },
    ]);
    assert.equal(sanitized.length, 2);
    assert.equal(sanitized[0].cssClass, longCss);
    assert.equal(sanitized[0].badge, longBadge);
    assert.equal(sanitized[0].attributes.title, longTitle);
    assert.equal('data-bad_key' in sanitized[0].attributes, false);
    assert.equal('onclick' in sanitized[0].attributes, false);
    assert.ok(Object.keys(sanitized[0].attributes).length <= 20);
    assert.equal(sanitized[0].roles.length, 20);
    assert.equal(sanitized[0].icon, null);
    assert.equal(sanitized[0].url, '');
    assert.equal(sanitized[0].visibleUntil, null);
    assert.equal(sanitized[0].visibilityExpression.length, 255);
    assert.ok(sanitized[0].label.trim().length > 0);
    assert.equal('promoLink' in sanitized[0].extra, false);
    assert.equal(({}).polluted, undefined);
    // Same-day schedule preserved, invalid cssClass cleared
    assert.equal(sanitized[1].visibleFrom, '2026-06-15T09:00');
    assert.equal(sanitized[1].visibleUntil, '2026-06-15');
    assert.equal(sanitized[1].cssClass, '');

    // 7. computeTreeDiff detects extra/attribute/responsive/expression changes
    const baseTree = [{ id: 'x1', type: 'custom', label: 'Home', url: '/', visible: true, extra: { bannerTitle: 'Old' }, attributes: {}, children: [] }];
    const editedTree = [{ id: 'x1', type: 'custom', label: 'Home', url: '/', visible: true, extra: { bannerTitle: 'New' }, attributes: {}, children: [] }];
    const diff = ctrl.computeTreeDiff(baseTree, editedTree);
    assert.equal(diff.changed, 1);
    assert.deepEqual(diff.changedLabels, ['Home']);

    // 8. buildTreeIndex & removeNodesByIds behavioral check
    const tree = [
        { id: 'r1', label: 'R1', children: [{ id: 'c1', label: 'C1', children: [] }] },
        { id: 'r2', label: 'R2', children: [] },
    ];
    const idx = ctrl.buildTreeIndex(tree);
    assert.equal(idx.depthById.get('c1'), 2);
    assert.equal(idx.subtreeDepthById.get('r1'), 2);
    assert.equal(idx.countById.get('r1'), 2);
    const pruned = ctrl.removeNodesByIds(tree, new Set(['c1']));
    assert.equal(pruned[0].children.length, 0);

    // 9. Round 13: createNodeFromSourceItem sanitizes dangerous URLs, icons, routeParams, lengths, and blank labels
    const sanitizedSourceNode = ctrl.createNodeFromSourceItem('cat', '42', {
        label: '   ',
        url: 'javascript:alert(1)',
        icon: '../secret',
        badge: 'B'.repeat(80),
        routeParams: { slug: 'ok', __proto__: { hacked: true } },
    });
    assert.equal(sanitizedSourceNode.type, 'cat');
    assert.equal(sanitizedSourceNode.entityId, '42');
    assert.equal(sanitizedSourceNode.url, '');
    assert.equal(sanitizedSourceNode.icon, null);
    assert.equal(sanitizedSourceNode.badge.length, 64);
    assert.ok(sanitizedSourceNode.label.trim().length > 0);
    assert.equal(({}).hacked, undefined);

    const slashSourceNode = ctrl.createNodeFromSourceItem('cat', '43', {
        label: 'L'.repeat(300),
        url: '\\\\evil.example/phish',
        icon: 'lucide:tag',
        badge: 'Hot',
    });
    assert.equal(slashSourceNode.label.length, 255);
    assert.equal(slashSourceNode.url, '');
    assert.equal(slashSourceNode.icon, 'lucide:tag');
    assert.equal(slashSourceNode.badge, 'Hot');

    // 10. Round 13: No-op sort guard skips pushHistory/dirty when already sorted, and sorts when out-of-order
    ctrl.history = [];
    ctrl.future = [];
    ctrl.collapsedIds = new Set(['p1']);
    ctrl.dirty = false;
    ctrl.mutationSeq = 0;
    ctrl.items = [
        {
            id: 'p1',
            label: 'Alpha',
            children: [
                { id: 'c1', label: 'Aardvark', children: [] },
                { id: 'c2', label: 'Zebra', children: [] },
            ],
        },
        { id: 'p2', label: 'Beta', children: [] },
    ];
    ctrl.sortRootAz();
    assert.equal(ctrl.history.length, 0);
    assert.equal(ctrl.dirty, false);

    ctrl.sortNodeChildren('p1', 'asc');
    assert.equal(ctrl.history.length, 0);
    assert.equal(ctrl.dirty, false);
    assert.equal(ctrl.collapsedIds.has('p1'), false);

    ctrl.items = [
        { id: 'p2', label: 'Beta', children: [] },
        { id: 'p1', label: 'Alpha', children: [] },
    ];
    ctrl.sortRootAz();
    assert.equal(ctrl.history.length, 1);
    assert.equal(ctrl.dirty, true);
    assert.deepEqual(ctrl.items.map((n) => n.id), ['p1', 'p2']);

    // 11. Round 13: removeNodesByIds invokes onRemove callback cleanly
    let removedCount = 0;
    const afterRemove = ctrl.removeNodesByIds(
        [{ id: 'k1', children: [] }, { id: 'k2', children: [{ id: 'k3', children: [] }] }],
        new Set(['k1', 'k3']),
        () => {
            removedCount++;
        },
    );
    assert.equal(removedCount, 2);
    assert.equal(afterRemove.length, 1);
    assert.equal(afterRemove[0].children.length, 0);

    // 12. Round 13: findScrollContainer detects scrollable ancestor and skips non-scrollable wrappers
    const prevWindow = globalThis.window;
    const prevDocument = globalThis.document;
    try {
        const docBody = {};
        const docEl = {};
        const scrollAncestor = {
            _overflowY: 'auto',
            scrollHeight: 900,
            clientHeight: 400,
            parentElement: docBody,
        };
        const nonScrollParent = {
            _overflowY: 'visible',
            scrollHeight: 400,
            clientHeight: 400,
            parentElement: scrollAncestor,
        };
        const leafTreeRoot = { parentElement: nonScrollParent };
        globalThis.document = { body: docBody, documentElement: docEl };
        globalThis.window = {
            getComputedStyle: (el) => ({ overflowY: el._overflowY || 'visible' }),
        };
        assert.equal(ctrl.findScrollContainer(leafTreeRoot), scrollAncestor);
    } finally {
        if (prevWindow === undefined) {
            delete globalThis.window;
        } else {
            globalThis.window = prevWindow;
        }
        if (prevDocument === undefined) {
            delete globalThis.document;
        } else {
            globalThis.document = prevDocument;
        }
    }

    // 13. Round 14: slugifyMenuCode, getGroupedMenus/syncCurrentMenuInCatalog & syncBrowserEditorUrl safety
    assert.equal(ctrl.slugifyMenuCode('Kurumsal & İletişim Menüsü 2026!'), 'kurumsal_iletisim_menusu_2026');
    assert.equal(ctrl.slugifyMenuCode('  --Footer---Bar--  '), 'footer_bar');

    ctrl.codeValue = 'topbar';
    ctrl.menuTitle = 'Üst Bar';
    ctrl.localeValue = 'tr';
    ctrl.maxDepthValue = 3;
    ctrl.items = [{ id: 'a1', label: 'A', children: [] }];
    ctrl.treeIndex = ctrl.buildTreeIndex(ctrl.items);
    ctrl.hasDraftValue = true;
    ctrl.localeSummaries = [{ locale: 'tr' }, { locale: 'en' }];
    ctrl.availableMenus = [
        { code: 'main', name: 'Ana Menü', locale: 'tr', maxDepth: 4, itemCount: 5, hasDraft: false },
        { code: 'main', name: 'Main Menu', locale: 'en', maxDepth: 4, itemCount: 2, hasDraft: true },
        { code: 'footer', name: 'Footer', locale: 'tr', maxDepth: 2, itemCount: 3, hasDraft: false },
    ];
    ctrl.syncCurrentMenuInCatalog();
    const grouped = ctrl.getGroupedMenus();
    assert.deepEqual(grouped.map((m) => m.code), ['main', 'footer', 'topbar']);
    assert.equal(grouped.find((m) => m.code === 'main').itemCount, 5);
    assert.equal(grouped.find((m) => m.code === 'topbar').itemCount, 1);
    assert.equal(grouped.find((m) => m.code === 'topbar').hasDraft, true);

    ctrl.revisionsUrlTemplateValue = '/api/revisions/__CODE__';
    ctrl.editorUrlTemplateValue = 'https://evil.example/panel/__CODE__';
    let replacedUrl = null;
    const prevWin = globalThis.window;
    try {
        globalThis.window = {
            location: { origin: 'https://panel.local' },
            history: {
                replaceState: (_s, _t, nextUrl) => {
                    replacedUrl = nextUrl;
                },
            },
        };
        ctrl.syncBrowserEditorUrl();
        assert.equal(ctrl.revisionsUrlValue, '/api/revisions/topbar?locale=tr');
        assert.equal(replacedUrl, null, 'Cross-origin editorUrlTemplate must not trigger history.replaceState');

        ctrl.editorUrlTemplateValue = '/panel/menu/builder/__CODE__';
        ctrl.syncBrowserEditorUrl();
        assert.equal(replacedUrl, '/panel/menu/builder/topbar');
    } finally {
        if (prevWin === undefined) {
            delete globalThis.window;
        } else {
            globalThis.window = prevWin;
        }
    }

    // 14. Round 15: clearAllLocalDraftsForCode removes all locale drafts without index-shift skipping,
    //     and modal open state blocks /, Ctrl+Z, and Ctrl+S background actions.
    const storeMap = new Map([
        ['liveux_mb_draft:promo:tr', '{"items":[]}'],
        ['liveux_mb_draft:promo:en', '{"items":[]}'],
        ['liveux_mb_draft:main:tr', '{"items":[]}'],
    ]);
    const prevWin15 = globalThis.window;
    const prevDoc15 = globalThis.document;
    try {
        globalThis.window = {
            localStorage: {
                get length() {
                    return storeMap.size;
                },
                key: (i) => Array.from(storeMap.keys())[i] ?? null,
                removeItem: (k) => storeMap.delete(k),
            },
        };
        ctrl.codeValue = 'promo';
        ctrl.pendingDraft = { items: [] };
        ctrl.clearAllLocalDraftsForCode('promo');
        assert.equal(ctrl.pendingDraft, null);
        assert.equal(storeMap.has('liveux_mb_draft:promo:tr'), false);
        assert.equal(storeMap.has('liveux_mb_draft:promo:en'), false);
        assert.equal(storeMap.has('liveux_mb_draft:main:tr'), true);

        const inputEl = { tagName: 'INPUT', closest: () => ctrl.element };
        ctrl.element.contains = (el) => el === inputEl;
        globalThis.document = { activeElement: inputEl, body: {} };
        ctrl.hasUtilityModalTarget = true;
        ctrl.utilityModalTarget = { hidden: false };
        ctrl.hasTreeSearchInputTarget = true;
        let focusCalled = false;
        ctrl.treeSearchInputTarget = { focus: () => { focusCalled = true; }, select: () => {} };
        let undoCalled = false;
        const origUndo15 = ctrl.undo;
        ctrl.undo = () => { undoCalled = true; };
        let saveCalled = false;
        const origSave15 = ctrl.save;
        ctrl.save = () => { saveCalled = true; };
        let preventedCtrlS = false;

        ctrl.onKeyDown({ key: '/', ctrlKey: false, metaKey: false, altKey: false, preventDefault: () => {} });
        ctrl.onKeyDown({ key: 'z', ctrlKey: true, metaKey: false, altKey: false, shiftKey: false, preventDefault: () => {} });
        ctrl.onKeyDown({ key: 's', ctrlKey: true, metaKey: false, altKey: false, preventDefault: () => { preventedCtrlS = true; } });

        assert.equal(focusCalled, false);
        assert.equal(undoCalled, false);
        assert.equal(saveCalled, false);
        assert.equal(preventedCtrlS, true);
        ctrl.undo = origUndo15;
        ctrl.save = origSave15;
    } finally {
        if (prevWin15 === undefined) {
            delete globalThis.window;
        } else {
            globalThis.window = prevWin15;
        }
        if (prevDoc15 === undefined) {
            delete globalThis.document;
        } else {
            globalThis.document = prevDoc15;
        }
    }

    assert.match(sourceCode, /this\.codeValue\s*!==\s*codeAtStart/);
    assert.match(sourceCode, /this\.codeValue\s*!==\s*startCode/);
    assert.match(sourceCode, /this\.codeValue\s*!==\s*reqCode/);
    assert.match(sourceCode, /name:\s*this\.menuTitle\s*\|\|\s*this\.humanizeCode\(this\.codeValue\)/);

    // 15. Round 16: Strict raw control-char rejection in isSafeUrl, save() sends menuTitle,
    //     Mega preview bannerUrl allows #/mailto:/tel: (parity with mega.html.twig), switchLocale batches locales.
    assert.equal(ctrl.isSafeUrl('/promo\r\nSet-Cookie: evil=1'), false);
    assert.equal(ctrl.isSafeUrl('https://example.com/\x00evil'), false);
    assert.equal(ctrl.isSafeUrl('  /clean-path  '), true);
    assert.match(sourceCode, /name:\s*this\.menuTitle\s*\|\|\s*null/);
    assert.match(sourceCode, /this\.isSafeUrl\(rawBannerUrl,\s*\{\s*allowRelative:\s*true,\s*allowMailtoTel:\s*true,\s*allowFragmentOnly:\s*true\s*\}\)/);
    assert.match(sourceCode, /switchLocale[\s\S]*?params\.set\('locales',\s*localeKeys\.join\(','\)\)/);

    // 16. Round 17: 100+ Searchable Menu Switcher (capped DOM rendering + filter), FileManager JS Bridge, and Mobile CSS hardening
    const manyMenus = Array.from({ length: 125 }, (_, i) => ({
        code: `menu_${i + 1}`,
        name: i === 124 ? 'Özel Alt Footer' : `Menü ${i + 1}`,
        maxDepth: 4,
    }));
    ctrl.element.setAttribute = () => {};
    ctrl.menuManagementEnabledValue = true;
    ctrl.hasMenuBarTarget = true;
    ctrl.menuBarTarget = {
        hidden: false,
        innerHTML: '',
        querySelector: () => null,
        querySelectorAll: () => [],
    };
    ctrl.availableMenus = manyMenus;
    ctrl.items = [];
    ctrl.codeValue = 'menu_1';
    ctrl.menuTitle = 'Menü 1';
    ctrl.menuSwitcherOpen = true;
    ctrl.menuSearchQuery = '';
    ctrl.menuSwitcherQuery = '';
    ctrl.renderMenuBar();

    const initialOptions = (ctrl.menuBarTarget.innerHTML.match(/class="lmb-menu-option /g) ?? []).length;
    assert.equal(initialOptions, 120);
    assert.match(ctrl.menuBarTarget.innerHTML, /\+5 /);
    assert.doesNotMatch(ctrl.menuBarTarget.innerHTML, /class="lmb-menu-tab /);

    ctrl.menuSwitcherQuery = 'alt footer';
    ctrl.renderMenuBar();
    assert.match(ctrl.menuBarTarget.innerHTML, /Özel Alt Footer/);
    assert.match(ctrl.menuBarTarget.innerHTML, /menu_125/);
    const filteredOptions = (ctrl.menuBarTarget.innerHTML.match(/class="lmb-menu-option /g) ?? []).length;
    assert.equal(filteredOptions, 1);

    // FileManager visual picker URL sanitization & config field schema
    ctrl.fileManagerEnabledValue = true;
    ctrl.extraFieldsValue = {
        heroImage: { type: 'image', label: 'Hero Görsel' },
    };
    const mediaHtml = ctrl.renderMediaFieldHTML({
        fieldName: 'bannerImage',
        inputId: 'lmb-test-banner',
        value: '/uploads/promo/banner.webp',
        placeholder: 'https://...',
    });
    assert.match(mediaHtml, /data-pick-media="bannerImage"/);
    assert.match(mediaHtml, /<img src="\/uploads\/promo\/banner\.webp"/);

    // Malicious URLs from FileManager or pasted input must NOT render <img> preview and must fail image-field validation
    const unsafeMediaHtml = ctrl.renderMediaFieldHTML({
        fieldName: 'heroImage',
        inputId: 'lmb-test-hero',
        value: 'javascript:alert(1)',
        placeholder: 'https://...',
    });
    assert.doesNotMatch(unsafeMediaHtml, /<img/);
    assert.equal(ctrl.isSafeUrl('#anchor-only', { allowRelative: true, allowMailtoTel: false, allowFragmentOnly: false }), false);
    assert.equal(ctrl.isSafeUrl('https://cdn.example.com/banner.jpg', { allowRelative: true, allowMailtoTel: false, allowFragmentOnly: false }), true);

    assert.match(sourceCode, /window\.LiveUXFileManager\?\.open/);
    assert.match(sourceCode, /liveux:file-manager:open/);
    assert.match(cssCode, /\.lmb-menu-popover\s*\{/);
    assert.match(cssCode, /@container lmb \(max-width:\s*420px\)/);
    assert.match(cssCode, /max-height:\s*86dvh/);

    // 17. Round 18: Switcher clamp (>120), ARIA combobox, FM disconnect cleanup, FORBIDDEN_MAP_KEYS, RTL text-align, demo isSafeImageUrl
    ctrl.menuSwitcherQuery = '';
    ctrl.menuSwitcherHighlightIdx = 140;
    ctrl.renderMenuBar();
    assert.equal(ctrl.menuSwitcherHighlightIdx, 119);
    assert.match(ctrl.menuBarTarget.innerHTML, /role="combobox"/);
    assert.match(ctrl.menuBarTarget.innerHTML, /id="lmb-menu-opt-/);
    assert.match(sourceCode, /this\.pendingFmCleanups/);
    assert.match(sourceCode, /openFileManagerPicker[\s\S]*?FORBIDDEN_MAP_KEYS\.has/);
    assert.match(sourceCode, /!this\.menuBarTarget\.querySelector\('\[data-menu-switcher\]'\)\?\.contains\(e\.target\)/);
    assert.match(cssCode, /\.lmb-menu-switcher-btn[\s\S]*?text-align:\s*start;/);
    assert.match(cssCode, /\.lmb-menu-option\s*\{[\s\S]*?text-align:\s*start;/);
    assert.doesNotMatch(cssCode, /\.lmb-tree-header-meta/);
    assert.match(demoHtml, /function\s+isSafeImageUrl\(/);
    assert.match(demoHtml, /cleaned\.startsWith\('\\\\'\)/);

    // 18. Round 19: discardServerDraft optimistic locking, auto-scroll bottom guard, maxDepth re-render, reduced motion
    assert.match(sourceCode, /async\s+discardServerDraft\(forceOverwrite\s*=\s*false\)/);
    assert.match(sourceCode, /discardDraft:\s*true,\s*expectedVersion:\s*this\.versionValue\s*\|\|\s*null,\s*forceOverwrite:\s*force/);
    assert.match(sourceCode, /scrollY\s*<\s*maxScrollY\s*-\s*1/);
    assert.match(sourceCode, /if\s*\(this\.maxDepthValue\s*!==\s*prevDepth\)\s*\{\s*this\.renderTree\(false\);/);
    assert.match(cssCode, /@media\s*\(prefers-reduced-motion:\s*reduce\)/);

    // 19. Round 20: JS/PHP isSafeUrl parity, 2048-char extra URL preservation, control-char/route sanitize, O(1) drop fast-path
    assert.equal(ctrl.isSafeUrl('http:evil.com'), false);
    assert.equal(ctrl.isSafeUrl('https:\\evil.com'), false);
    assert.equal(ctrl.isSafeUrl('java script:alert(1)'), false);
    assert.equal(ctrl.isSafeUrl('https://example.com/ok'), true);
    assert.equal(ctrl.isSafeUrl('?page=2'), true);

    const signedBanner = 'https://cdn.example.com/signed/' + 'a'.repeat(1450) + '.webp';
    const r20Sanitized = ctrl.sanitizeImportedTree([{
        id: 'r20-1',
        type: 'custom',
        label: "Clean\r\nLabel\x00",
        url: '/ok',
        route: 'invalid route!',
        extra: { bannerImage: signedBanner },
    }]);
    assert.equal(r20Sanitized[0].extra.bannerImage, signedBanner);
    assert.equal(r20Sanitized[0].label, 'CleanLabel');
    assert.equal(r20Sanitized[0].route, null);

    assert.match(sourceCode, /document\.elementFromPoint\(/);
    assert.match(sourceCode, /const switched = await this\.switchMenu\(/);
    assert.match(sourceCode, /searchInput\.removeAttribute\('aria-activedescendant'\)/);

    // 20. Round 21: Multi-instance unique DOM IDs, memoized menu/locale bar renders, maxlength="2048" on URL/image inputs
    assert.match(sourceCode, /let controllerInstanceSeq = 0;/);
    assert.match(sourceCode, /this\.instanceUid = `i\$\{\+\+controllerInstanceSeq\}`;/);
    assert.match(mediaHtml, /maxlength="2048"/);
    assert.match(sourceCode, /data-field="url"[\s\S]*?maxlength="2048"|maxlength="2048"[\s\S]*?data-field="url"/);
    assert.match(sourceCode, /data-extra-field="bannerUrl"[\s\S]*?maxlength="2048"|maxlength="2048"[\s\S]*?data-extra-field="bannerUrl"/);

    // Verify renderMenuBar skips redundant innerHTML writes when signature is unchanged
    ctrl.instanceUid = 'i77';
    ctrl.lastMenuBarSig = null;
    ctrl.menuSwitcherOpen = false;
    ctrl.menuSwitcherQuery = '';
    ctrl.menuSwitcherHighlightIdx = 0;
    let menuBarWrites = 0;
    let menuBarHtml = '';
    ctrl.menuBarTarget = {
        hidden: false,
        get innerHTML() {
            return menuBarHtml;
        },
        set innerHTML(val) {
            menuBarWrites += 1;
            menuBarHtml = String(val);
        },
        querySelector: () => null,
        querySelectorAll: () => [],
    };
    ctrl.renderMenuBar();
    ctrl.renderMenuBar();
    assert.equal(menuBarWrites, 1, 'renderMenuBar should skip redundant DOM rewrites when state is unchanged');
    assert.match(menuBarHtml, /id="lmb-menu-listbox-i77-/);
    assert.match(menuBarHtml, /id="lmb-menu-opt-i77-/);

    // 21. Round 22: Switcher sig sync, memoized refreshLoadedSources, deleteCurrentMenu race guard, mobile popover max-width & demo/docs parity
    assert.match(sourceCode, /computeMenuBarSig\(uid,\s*activeEntry,\s*grouped\)/);
    assert.match(sourceCode, /!this\.element\.isConnected \|\| this\.codeValue !== deletedCode \|\| this\.menuAbortController !== null/);
    assert.match(cssCode, /@container lmb \(max-width:\s*580px\)[\s\S]*?\.lmb-menu-popover\s*\{[^}]*max-width:\s*100%;/);

    let sourceRenderCalls = 0;
    ctrl.lastInMenuSig = null;
    ctrl.sourceState = { cat: { loaded: true } };
    ctrl.items = [{ id: 's1', type: 'cat', entityId: '42', label: 'Cat 42', children: [] }];
    const origRenderSourceList = ctrl.renderSourceList;
    ctrl.renderSourceList = () => {
        sourceRenderCalls += 1;
    };
    try {
        ctrl.refreshLoadedSources();
        ctrl.refreshLoadedSources();
        assert.equal(sourceRenderCalls, 1, 'refreshLoadedSources should skip redundant source DOM rewrites when inMenuSet is unchanged');
    } finally {
        ctrl.renderSourceList = origRenderSourceList;
    }

    const docsHtml = fs.readFileSync(path.resolve(__dirname, '../../docs/index.html'), 'utf8');
    assert.equal(demoHtml, docsHtml, 'demo/index.html and docs/index.html must remain byte-for-byte identical');
    assert.match(demoHtml, /content:\s*'↳ Drop as child'/);
    assert.match(demoHtml, /content:\s*'Maximum depth reached'/);
    assert.match(demoHtml, /\^https\?:\\\/\\\/\[\^\/\?#\\\\\]\+\(\?:\[\/\?#\]\|\$\)\/i/);

    // 22. Round 23: syncCurrentMenuInCatalog ignores stale treeIndex, pointercancel pointerId guard, modal focus body exclusion, disconnect guard after lockServerIcon
    ctrl.codeValue = 'fresh_menu';
    ctrl.localeValue = '';
    ctrl.menuTitle = 'Fresh Menu';
    ctrl.maxDepthValue = 3;
    ctrl.availableMenus = [];
    ctrl.treeIndex = { byId: new Map([['old1', {}], ['old2', {}], ['old3', {}]]) };
    ctrl.items = [{ id: 'only1', type: 'custom', label: 'Only One', url: '/', children: [] }];
    ctrl.syncCurrentMenuInCatalog();
    assert.equal(ctrl.availableMenus[0].itemCount, 1, 'syncCurrentMenuInCatalog must count this.items instead of stale treeIndex');

    assert.match(sourceCode, /this\.boundPointerCancel = \(e\) => \{[\s\S]*?e\.pointerId !== this\.dragState\.pointerId/);
    assert.match(sourceCode, /active !== document\.body && active !== document\.documentElement/);
    assert.match(sourceCode, /await this\.lockServerIcon\(picked\);\s*if \(!this\.element\.isConnected \|\| !this\.hasTreeRootTarget\)/);

    // 23. Round 24: Stimulus target getter guards, scrollable context menu scroll ignore, dark-mode demo contrast
    assert.doesNotMatch(sourceCode, /this\.treeRootTarget\?\./);
    assert.doesNotMatch(sourceCode, /this\.contextMenuTarget\?\./);
    assert.match(sourceCode, /e\.type === 'scroll' && this\.hasContextMenuTarget && this\.contextMenuTarget\.contains\(e\.target\)/);

    let ctxClosed = false;
    const origCloseCtx = ctrl.closeContextMenu;
    ctrl.hasContextMenuTarget = true;
    const innerEl = {};
    ctrl.contextMenuTarget = { contains: (target) => target === innerEl };
    ctrl.closeContextMenu = () => {
        ctxClosed = true;
    };
    try {
        ctrl.onContextDismiss({ type: 'scroll', target: innerEl });
        assert.equal(ctxClosed, false, 'Scrolling inside the context menu itself must not dismiss it');
        ctrl.onContextDismiss({ type: 'scroll', target: {} });
        assert.equal(ctxClosed, true, 'Scrolling outside the context menu should dismiss it');
    } finally {
        ctrl.closeContextMenu = origCloseCtx;
    }

    assert.match(demoHtml, /\.lmb-icon-choice\.is-selected\s*\{[^}]*color:\s*var\(--lmb-on-primary,\s*#fff\);/);

    // 24. Round 25: Timezone calendar rollover rejection, date-only visibleUntil end-of-day, SEO rel preservation, drag cancel & preview parity
    assert.equal(ctrl.parseScheduleDate('2026-02-31T10:00:00Z'), null, 'Invalid calendar date with Z suffix must not roll over');
    assert.equal(ctrl.parseScheduleDate('2026-02-30T10:00:00+03:00'), null, 'Invalid calendar date with offset must not roll over');
    assert.equal(ctrl.parseScheduleDate('2026-06-01T10:00:00+25:00'), null, 'Out-of-range timezone offset must be rejected');
    assert.equal(ctrl.toDateTimeLocalValue('2026-06-01', true), '2026-06-01T23:59', 'Date-only visibleUntil should map to 23:59');
    assert.equal(ctrl.toDateTimeLocalValue('2026-06-01', false), '2026-06-01T00:00');

    const r25Imported = ctrl.sanitizeImportedTree([{
        id: 'r25-1',
        type: 'custom',
        label: 'Scheduled',
        url: '/promo',
        visibleFrom: '2026-02-31T10:00:00Z',
        visibleUntil: '2026-06-01',
    }]);
    assert.equal(r25Imported[0].visibleFrom, null);
    assert.equal(r25Imported[0].visibleUntil, '2026-06-01');

    assert.match(sourceCode, /const managed = new Set\(\['nofollow', 'sponsored', 'ugc'\]\);/);
    assert.match(sourceCode, /renderTree\(emitChange = true\)\s*\{[\s\S]{0,220}if \(this\.dragState\)\s*\{\s*this\.cancelDrag\(\);\s*\}/);
    assert.match(sourceCode, /return roles\.some\(\(r\) => r !== 'IS_GUEST'\);/);
    assert.match(sourceCode, /\$\{safeBannerUrl !== '' && bannerCta !== '' \?/);

    // 25. Round 26: Bulk filter pruning + no-op show/hide guard, history.state preservation, deleteCurrentMenu failure guard, maxDepth history pruning & import drift guard
    ctrl.items = [
        { id: 'vis1', type: 'custom', label: 'Visible', url: '/v', visible: true, children: [] },
        { id: 'hid1', type: 'custom', label: 'Filtered Out', url: '/h', visible: true, children: [] },
    ];
    ctrl.treeIndex = ctrl.buildTreeIndex(ctrl.items);
    ctrl.lastFilterState = { visibleIds: new Set(['vis1']), matchIds: new Set(['vis1']) };
    ctrl.selectedIds = new Set(['vis1', 'hid1']);
    ctrl.history = [];
    ctrl.applyBulkAction('show');
    assert.equal(ctrl.history.length, 0, 'No-op bulk show on already-visible items must not push history');

    ctrl.selectedIds = new Set(['vis1', 'hid1']);
    ctrl.selectMode = true;
    ctrl.hasBulkBarTarget = true;
    ctrl.bulkBarTarget = { hidden: false, innerHTML: '', querySelectorAll: () => [] };
    ctrl.renderBulkBar();
    assert.equal(ctrl.selectedIds.has('hid1'), false, 'renderBulkBar must prune filtered-out selected IDs');
    assert.equal(ctrl.selectedIds.has('vis1'), true);

    assert.match(sourceCode, /window\.history\.replaceState\(window\.history\.state,/);
    assert.match(sourceCode, /if \(this\.maxDepthValue < prevDepth\)[\s\S]{0,900}filterPaired\(this\.history, this\.healthHistory\)/);
    assert.match(sourceCode, /if \(data\.hasDraft !== undefined\)/);
    assert.match(sourceCode, /handleImportJson\(event\)[\s\S]{0,400}const codeAtStart = this\.codeValue;[\s\S]{0,600}this\.codeValue !== codeAtStart \|\| this\.localeValue !== localeAtStart/);

    // 26. Round 27: Multi close-btn modal binding, root '/' duplicate detection, numeric ID normalization/diff & demo sync
    assert.match(sourceCode, /const closeBtns = modal\.querySelectorAll\('\[data-utility-close\]'\);/);
    assert.match(sourceCode, /async fetchIcons\(\)\s*\{[\s\S]{0,120}clearTimeout\(this\.iconSearchTimer\);/);

    assert.equal(ctrl.getDuplicateKey({ type: 'custom', url: '/' }), 'url:/');
    const dupMap = ctrl.computeDuplicateKeys([
        { id: 'r1', type: 'custom', label: 'Home 1', url: '/', children: [] },
        { id: 'r2', type: 'custom', label: 'Home 2', url: '/', children: [] },
    ]);
    assert.equal(dupMap.get('url:/'), 2, 'Two root "/" links must be detected as duplicates');

    const normNumeric = ctrl.normalizeNodeMaps([{ id: 42, type: 'custom', label: 2026, url: '/2026' }]);
    assert.equal(normNumeric[0].id, '42');
    const numDiff = ctrl.computeTreeDiff(
        [{ id: 42, type: 'custom', label: 'Same', url: '/a', visible: true }],
        [{ id: '42', type: 'custom', label: 'Same', url: '/a', visible: true }],
    );
    assert.equal(numDiff.added, 0);
    assert.equal(numDiff.removed, 0);

    const numFilter = ctrl.computeCombinedFilter(normNumeric, '2026', 'all');
    assert.equal(numFilter.matchIds.has('42'), true);

    const docsHtml27 = fs.readFileSync(path.resolve(__dirname, '../../docs/index.html'), 'utf8');
    assert.equal(demoHtml, docsHtml27, 'demo/index.html and docs/index.html must stay byte-for-byte identical');

    // 27. Round 28: No-op move skips redundant renderTree, duplicateNodeById highlights copy, failed delete switch resets insertTarget, modal focus restore
    ctrl.items = [{ id: 'top1', type: 'custom', label: 'Top', url: '/t', children: [] }];
    ctrl.treeIndex = ctrl.buildTreeIndex(ctrl.items);
    ctrl.movingNodeId = null;
    let noopRenderCalls = 0;
    const origRenderTree28 = ctrl.renderTree;
    ctrl.renderTree = () => {
        noopRenderCalls += 1;
    };
    try {
        ctrl.moveNodeToRootEdge('top1', 'top');
        assert.equal(noopRenderCalls, 0, 'No-op moveNodeToRootEdge when not in Move Mode must not trigger full renderTree');
    } finally {
        ctrl.renderTree = origRenderTree28;
    }

    assert.match(sourceCode, /duplicateNodeById\(id\)[\s\S]{0,1500}this\.highlightMovedNode\(copy\.id\);/);
    assert.match(sourceCode, /this\.utilityModalTarget\.querySelector\(`\[data-preview-mega-idx="\$\{this\.escapeSelector\(String\(this\.previewMegaIndex\)\)\}"\]`\)\?\.focus\(\);/);
    assert.match(sourceCode, /this\.menuBarTarget\.querySelector\('\[data-open-edit-menu\]'\)\?\.focus\(\);/);

    // 28. Round 29: close-edit data-id + button selector, Turbo form hiddenInput hydration, cleanupTransientDom sync & deleteCurrentMenu locale reset
    assert.match(sourceCode, /data-node-action="close-edit" data-id="\$\{this\.escapeAttr\(item\.id\)\}"/);
    assert.match(sourceCode, /button\[data-node-action="toggle-edit"\]\[data-id="\$\{this\.escapeSelector\(/);
    assert.match(sourceCode, /cleanupTransientDom\(\)\s*\{[\s\S]{0,450}this\.compactMode = false;[\s\S]{0,120}this\.selectMode = false;/);
    assert.match(sourceCode, /if \(this\.hasHiddenInputTarget && typeof this\.hiddenInputTarget\.value === 'string'/);

    // 29. Round 30 (Sweep 2): Event delegation on treeRoot, LiveComponent data-live-ignore, numeric ID preservation in sanitizeImportedTree, and icon preview cancellation
    assert.match(sourceCode, /this\.treeRootTarget\.addEventListener\('click', this\.boundTreeClick\)/);
    assert.match(sourceCode, /this\.treeRootTarget\.removeEventListener\('click', this\.boundTreeClick\)/);
    assert.match(sourceCode, /clearTimeout\(this\.iconPreviewTimer\);[\s\S]{0,200}this\.iconPreviewAbortController\.abort\(\)/);
    assert.match(sourceCode, /st\.loaded && !st\.hasMore/);

    const sanitizedNumeric = ctrl.sanitizeImportedTree([{ id: 42, type: 'custom', label: 'Numeric', url: '/num' }]);
    assert.equal(sanitizedNumeric[0].id, '42', 'sanitizeImportedTree must preserve numeric node IDs');

    const componentTwig = fs.readFileSync(path.resolve(__dirname, '../../templates/components/menu_builder.html.twig'), 'utf8');
    assert.match(componentTwig, /<div class="lmb-container" data-live-ignore>/);
    assert.match(componentTwig, /data-liveux--menu-builder-target="contextMenu" role="menu" hidden data-live-ignore/);

    // 30. Round 30 (Hardening): hiddenInput sanitization, normalizeNodeMaps non-object & prototype-key filtering, search/filter cleanup, bulk/clean focus restoration
    const pollutedExtra = JSON.parse('{"__proto__":{"polluted":1},"constructor":"bad","ok":"yes"}');
    const normalizedHardened = ctrl.normalizeNodeMaps([
        null,
        'corrupt',
        123,
        ['nested-array'],
        { id: 'ok1', type: 'custom', label: 'Safe', url: '/safe', extra: pollutedExtra },
    ]);
    assert.equal(normalizedHardened.length, 1, 'normalizeNodeMaps must drop non-plain-object entries');
    assert.equal(normalizedHardened[0].id, 'ok1');
    assert.equal(Object.prototype.hasOwnProperty.call(normalizedHardened[0].extra, '__proto__'), false);
    assert.equal(Object.prototype.hasOwnProperty.call(normalizedHardened[0].extra, 'constructor'), false);
    assert.equal(normalizedHardened[0].extra.ok, 'yes');
    assert.equal(({}).polluted, undefined);

    assert.match(sourceCode, /this\.sanitizeImportedTree\(parsedHidden, this\.maxDepthValue, MAX_SERVER_NODES\)/);
    assert.match(sourceCode, /cleanupTransientDom\(\)\s*\{[\s\S]{0,650}this\.searchQuery = '';[\s\S]{0,80}this\.activeFilter = 'all';[\s\S]{0,160}this\.treeSearchInputTarget\.value = '';/);
    assert.match(sourceCode, /applyBulkAction\(op\)\s*\{[\s\S]{0,4000}this\.restoreTreeFocus\(\);/);
    assert.match(sourceCode, /cleanBrokenItems\(\)\s*\{[\s\S]{0,1500}this\.restoreTreeFocus\(\);/);

    // 31. Round 31 (Sweep 3): clearAll has no ReferenceError, delegated disabled/MoveMode guards, overlay close, 4096 extra cap, WCAG danger button
    assert.equal(/clearAll\(\)[\s\S]{0,400}\bif\s*\(\s*op\s*===/.test(sourceCode), false, 'clearAll() must never reference undefined op');
    assert.match(sourceCode, /if \(el\.disabled \|\| el\.getAttribute\('aria-disabled'\) === 'true'\)/);
    assert.match(sourceCode, /if \(this\.movingNodeId !== null && action !== 'cancel-move' && action !== 'collapse'\)/);
    assert.match(sourceCode, /this\.searchQuery\.trim\(\) !== ''[\s\S]{0,60}this\.activeFilter !== 'all'/);
    assert.match(cssCode, /\.lmb-btn-danger\s*\{\s*background:\s*#dc2626;/);

    const longExtraVal = 'x'.repeat(2500);
    const sanitizedLongExtra = ctrl.sanitizeImportedTree([{ id: 'e1', type: 'custom', label: 'Long', url: '/l', extra: { description: longExtraVal } }]);
    assert.equal(sanitizedLongExtra[0].extra.description.length, 2500, 'sanitizeImportedTree must preserve non-URL extra strings up to 4096 chars');

    // 32. Round 31 (Hardening): live clearAll() execution, Safari space-separated tz dates, syncDomValuesSnapshot, persistLocalDraft banner clear, mobile preview indent, modal @media, demo/docs parity
    const prevWindow31 = globalThis.window;
    const prevDoc31 = globalThis.document;
    let clearFocusRestored = false;
    const origRestoreFocus31 = ctrl.restoreTreeFocus;
    const origRenderTree31 = ctrl.renderTree;
    ctrl.restoreTreeFocus = () => {
        clearFocusRestored = true;
    };
    ctrl.renderTree = () => {};
    globalThis.window = { ...(prevWindow31 || {}), confirm: () => true, removeEventListener() {}, addEventListener() {}, localStorage: { setItem() {}, removeItem() {} } };
    globalThis.document = prevDoc31 || { removeEventListener() {}, addEventListener() {} };
    try {
        ctrl.items = [{ id: 'c1', type: 'custom', label: 'Temp', url: '/tmp', children: [] }];
        ctrl.history = [];
        ctrl.clearAll();
        assert.equal(ctrl.items.length, 0, 'clearAll() must empty items without throwing ReferenceError');
        assert.equal(clearFocusRestored, true, 'clearAll() must restore tree focus');
    } finally {
        globalThis.window = prevWindow31;
        globalThis.document = prevDoc31;
        ctrl.restoreTreeFocus = origRestoreFocus31;
        ctrl.renderTree = origRenderTree31;
    }

    const spaceTzDate = ctrl.parseScheduleDate('2026-05-01 10:00:00+03:00');
    assert.ok(spaceTzDate instanceof Date, 'parseScheduleDate must parse space-separated datetimes with timezone');
    assert.equal(spaceTzDate.getTime(), Date.UTC(2026, 4, 1, 7, 0, 0));

    ctrl.menuTitle = 'Updated Footer';
    ctrl.availableMenus = [{ code: 'footer', name: 'Updated Footer', itemCount: 1 }];
    ctrl.localeSummaries = [{ locale: 'en', itemCount: 1, savedItemCount: 1, hasDraft: false }];
    ctrl.brokenIds = new Set(['b1']);
    ctrl.staleLabels = { s1: 'Fresh' };
    ctrl.syncDomValuesSnapshot([{ id: 'f1', type: 'custom', label: 'Footer Link', url: '/f', children: [] }]);
    assert.equal(ctrl.menuTitleValue, 'Updated Footer');
    assert.equal(ctrl.itemsValue.length, 1);
    assert.equal(ctrl.itemsValue[0].id, 'f1');
    assert.deepEqual(ctrl.brokenIdsValue, ['b1']);
    assert.equal(ctrl.staleLabelsValue.s1, 'Fresh');

    let draftBannerRendered = false;
    const origRenderDraftBanner31 = ctrl.renderDraftBanner;
    ctrl.renderDraftBanner = () => {
        draftBannerRendered = true;
    };
    ctrl.saveUrlValue = '/api/save';
    ctrl.hasHiddenInputTarget = false;
    ctrl.dirty = true;
    ctrl.pendingDraft = { savedAt: '2026-05-01T00:00:00Z', items: [] };
    globalThis.window = { ...(prevWindow || {}), localStorage: { setItem() {}, removeItem() {} } };
    try {
        ctrl.persistLocalDraft();
        assert.equal(ctrl.pendingDraft, null, 'persistLocalDraft must clear stale pendingDraft banner state');
        assert.equal(draftBannerRendered, true);
    } finally {
        globalThis.window = prevWindow;
        ctrl.renderDraftBanner = origRenderDraftBanner31;
    }

    assert.match(sourceCode, /style="padding-inline-start:\$\{depth > 1 \? 16 : 0\}px;"/);
    assert.match(sourceCode, /if \(targetLocale === currentLoc\)[\s\S]{0,120}this\.localeAbortController\.abort\(\)/);
    assert.match(sourceCode, /if \(cleanCode === this\.codeValue\)[\s\S]{0,120}this\.menuAbortController\.abort\(\)/);
    assert.match(sourceCode, /host\.dataset\.lmbFmReadyFailed === '1'/);
    assert.match(sourceCode, /data-liveux--file-manager-bundle--dialog-frame-url-value'\) !== safeDialogUrl/);
    assert.match(cssCode, /@media \(max-width: 640px\)[\s\S]{0,400}\.lmb-modal \.lmb-editor-grid/);
    assert.match(cssCode, /@media \(max-width: 420px\)[\s\S]{0,160}\.lmb-modal-actions/);
    assert.doesNotMatch(cssCode, /\.lmb-menu-popover\[hidden\]/);

    const demoHtml31 = fs.readFileSync(path.resolve(__dirname, '../../demo/index.html'), 'utf8');
    const docsHtml31 = fs.readFileSync(path.resolve(__dirname, '../../docs/index.html'), 'utf8');
    assert.equal(demoHtml31, docsHtml31, 'demo/index.html and docs/index.html must remain byte-for-byte identical');
    assert.match(demoHtml31, /\.preview-nav-item:focus-within > \.preview-dropdown/);
    assert.match(demoHtml31, /dragRafId = requestAnimationFrame/);
    assert.match(demoHtml31, /if \(next\.code === state\.activeMenuCode\)/);

    // 33. Round 32 (Sweep 4): pointer capture, focus-trap/icon-picker/deleteCurrentMenu focus restore, sanitizeImportedTree extra parity
    assert.match(sourceCode, /handle\.setPointerCapture\?\.\(e\.pointerId\)/);
    assert.match(sourceCode, /this\.dragState\.handle\?\.releasePointerCapture\?\.\(this\.dragState\.pointerId\)/);
    assert.match(sourceCode, /this\.utilityModalTarget\.querySelector\('\[data-preview-date\]'\)\?\.focus\(\)/);
    assert.doesNotMatch(sourceCode, /\[data-menu-switcher-btn\]/);

    ctrl.extraFieldsValue = {
        accent: { type: 'color', label: 'Accent' },
        layout: { type: 'select', label: 'Layout', options: { grid: 'Grid', list: 'List' } },
        promo: { type: 'url', label: 'Promo' },
    };
    const sanitizedParity = ctrl.sanitizeImportedTree([{
        id: 'p1',
        type: 'custom',
        label: 'Parity',
        url: '/ok',
        routeParams: { "bad\x00key": 'v', ok: "a\nb" },
        extra: {
            accent: 'red;background:url(x)',
            layout: 'injected',
            promo: "https://example.com\n",
            bannerImage: 999,
            note: "hello\x00world",
        },
    }]);
    assert.equal(sanitizedParity[0].routeParams.ok, 'ab');
    assert.equal(Object.hasOwn(sanitizedParity[0].routeParams, "bad\x00key"), false);
    assert.equal(Object.hasOwn(sanitizedParity[0].extra, 'accent'), false);
    assert.equal(Object.hasOwn(sanitizedParity[0].extra, 'layout'), false);
    assert.equal(Object.hasOwn(sanitizedParity[0].extra, 'promo'), false);
    assert.equal(Object.hasOwn(sanitizedParity[0].extra, 'bannerImage'), false);
    assert.equal(sanitizedParity[0].extra.note, 'helloworld');

    // 34. Round 32 (Hardening): fractional-second ISO dates, Turbo icon/health snapshots, moveSiblingEdge filter guard, Move Mode deadlocks, mouse release cancel, High Contrast & RTL CSS, demo drop-target eval
    const fracNodes = ctrl.sanitizeImportedTree([{
        id: 'frac1',
        type: 'custom',
        label: 'Frac',
        url: '/frac',
        visibleFrom: '2026-06-01T00:00:00.000Z',
        visibleUntil: '2026-06-02 12:30:45.123456+03:00',
    }]);
    assert.equal(fracNodes[0].visibleFrom, '2026-06-01T00:00:00.000Z');
    assert.equal(fracNodes[0].visibleUntil, '2026-06-02 12:30:45.123456+03:00');

    ctrl.brokenIds = new Set(['b1']);
    ctrl.staleLabels = { s1: 'Fresh' };
    ctrl.lockedIcons = new Set(['lucide:home']);
    ctrl.svgCache = new Map([['lucide:home', '<svg></svg>'], ['lucide:unused', '<svg></svg>']]);
    ctrl.syncDomValuesSnapshot([{ id: 'i1', type: 'custom', label: 'Home', url: '/', icon: 'lucide:home', children: [] }]);
    ctrl.brokenIds.clear();
    ctrl.staleLabels = {};
    ctrl.syncDomValuesSnapshot();
    assert.deepEqual(ctrl.brokenIdsValue, ['b1'], 'syncDomValuesSnapshot() without itemsSnapshot must preserve server brokenIds');
    assert.equal(ctrl.staleLabelsValue.s1, 'Fresh');
    assert.deepEqual(ctrl.lockedIconsValue, ['lucide:home']);
    assert.equal(ctrl.iconSvgsValue['lucide:home'], '<svg></svg>');
    assert.equal(Object.hasOwn(ctrl.iconSvgsValue, 'lucide:unused'), false);

    ctrl.items = [
        { id: 'm1', type: 'custom', label: 'First', url: '/1', children: [] },
        { id: 'm2', type: 'custom', label: 'Second', url: '/2', children: [] },
    ];
    ctrl.treeIndex = ctrl.buildTreeIndex(ctrl.items);
    ctrl.lastFilterState = { visibleIds: new Set(['m2']), matchIds: new Set(['m2']) };
    ctrl.moveSiblingEdge('m2', 'top');
    assert.equal(ctrl.items[0].id, 'm1', 'moveSiblingEdge must be a no-op while a search/status filter is active');
    ctrl.lastFilterState = null;

    assert.match(sourceCode, /onTreeRootContextMenu\(e\)\s*\{\s*if \(this\.movingNodeId !== null\)/);
    assert.match(sourceCode, /if \(e\.altKey && activeCard && !isFormField && this\.movingNodeId === null/);
    assert.match(sourceCode, /if \(e\.pointerType === 'mouse' && e\.buttons === 0\)\s*\{\s*this\.cancelDrag\(\);/);
    assert.match(sourceCode, /listEl\.onclick = \(e\) => \{/);
    assert.match(cssCode, /outline:\s*2px solid transparent;\s*outline-offset:\s*1px;/);
    assert.match(cssCode, /\[dir="rtl"\] \[data-ctx-action="add-child"\] svg/);
    assert.match(cssCode, /\[dir="rtl"\] \[data-modal-lift-root\] svg/);

    const demoHtml32 = fs.readFileSync(path.resolve(__dirname, '../../demo/index.html'), 'utf8');
    const docsHtml32 = fs.readFileSync(path.resolve(__dirname, '../../docs/index.html'), 'utf8');
    assert.equal(demoHtml32, docsHtml32, 'demo/index.html and docs/index.html must remain byte-for-byte identical');
    assert.match(demoHtml32, /function evaluateDropTarget\(clientX, clientY\)/);
    assert.match(demoHtml32, /getElementById\('menuPopoverList'\)\.addEventListener\('keydown'/);

    // 35. Round 33 (Sweep-5): AltGr guard, control-char URL trim parity, switcher tabindex/focusout, modal overlay exclusivity, compact-pro dark mode
    assert.equal(ctrl.isSafeUrl('https://example.com\t'), false, 'Trailing control chars must be rejected before trim');
    assert.equal(ctrl.isSafeUrl('\n/admin'), false, 'Leading control chars must be rejected before trim');
    assert.equal(ctrl.isSafeUrl('  /clean-path  '), true, 'Plain ASCII spaces around safe relative paths remain valid');
    assert.match(sourceCode, /if \(e\.altKey && activeCard && !isFormField && this\.movingNodeId === null && !this\.dragState && !e\.ctrlKey && !e\.metaKey\)/);
    assert.match(sourceCode, /role="option"\s+tabindex="-1"/);
    assert.match(sourceCode, /switcherEl\?\.addEventListener\('focusout'/);
    assert.match(sourceCode, /openMoveModal\(id\)[\s\S]{0,400}this\.closeMenuSwitcher\(\);\s*this\.closeContextMenu\(\);\s*this\.closeUtilityModal\(\);/);
    assert.match(sourceCode, /openPreviewModal\(\)[\s\S]{0,300}this\.closeMenuSwitcher\(\);\s*this\.closeContextMenu\(\);\s*this\.closeMoveModal\(\);/);
    assert.match(sourceCode, /ctx\.node\.extra\[key\] = isUrlOrImage \? String\(input\.value\)\.trim\(\) : input\.value;/);
    assert.match(demoHtml32, /\[data-theme="dark"\]\[data-skin="compact-pro"\]/);

    // 36. Round 33 (Hardening): save() in-flight health snapshot override, filterTimer cancel on renderTree, Move/Select mutual exclusion, Form Mode icon snapshot, cloneAbortController, WCAG dark contrast & forced-colors drop line
    ctrl.brokenIds = new Set(['stale-client']);
    ctrl.staleLabels = { x: 'Client' };
    ctrl.svgCache = new Map([['lucide:rocket', '<svg></svg>'], ['lucide:home', '<svg></svg>']]);
    ctrl.lockedIcons = new Set(['lucide:rocket']);
    ctrl.items = [{ id: 'unsaved', type: 'custom', label: 'Draft', url: '/d', icon: 'lucide:rocket', children: [] }];
    ctrl.syncDomValuesSnapshot(
        [{ id: 'saved', type: 'custom', label: 'Saved', url: '/s', icon: 'lucide:home', children: [] }],
        { brokenIds: ['b_srv'], staleLabels: { saved: 'Server Fresh' } },
    );
    assert.deepEqual(ctrl.brokenIdsValue, ['b_srv'], 'syncDomValuesSnapshot must honor server healthOverride over stale live brokenIds');
    assert.equal(ctrl.staleLabelsValue.saved, 'Server Fresh');
    assert.equal(ctrl.iconSvgsValue['lucide:home'], '<svg></svg>');
    assert.equal(ctrl.iconSvgsValue['lucide:rocket'], '<svg></svg>', 'syncDomValuesSnapshot must preserve cached SVGs for unsaved draft items too');

    ctrl.selectMode = true;
    ctrl.selectedIds = new Set(['unsaved']);
    ctrl.hasSelectModeBtnTarget = false;
    ctrl.treeIndex = ctrl.buildTreeIndex(ctrl.items);
    const origRenderTree33 = ctrl.renderTree;
    ctrl.renderTree = () => {};
    try {
        ctrl.startMoveMode('unsaved');
        assert.equal(ctrl.movingNodeId, 'unsaved');
        assert.equal(ctrl.selectMode, false, 'startMoveMode must exit selectMode');
        assert.equal(ctrl.selectedIds.size, 0);

        ctrl.toggleSelectMode();
        assert.equal(ctrl.selectMode, true);
        assert.equal(ctrl.movingNodeId, null, 'toggleSelectMode must clear movingNodeId');
    } finally {
        ctrl.renderTree = origRenderTree33;
        ctrl.selectMode = false;
        ctrl.movingNodeId = null;
    }

    assert.match(sourceCode, /renderTree\(emitChange = true\)\s*\{\s*clearTimeout\(this\.filterTimer\);\s*this\.filterTimer = null;/);
    assert.match(sourceCode, /this\.abortPendingClone\(\);/);
    assert.match(sourceCode, /this\.syncIconValuesSnapshot\(\[this\.items\]\);/);
    assert.match(cssCode, /--lmb-primary-text:\s*#a5b4fc;/);
    assert.match(cssCode, /--lmb-primary-text:\s*#93c5fd;/);
    assert.match(cssCode, /@media \(forced-colors: active\)/);
    assert.match(cssCode, /border-top:\s*2\.5px solid var\(--lmb-primary\);/);

    const demoHtml33 = fs.readFileSync(path.resolve(__dirname, '../../demo/index.html'), 'utf8');
    const docsHtml33 = fs.readFileSync(path.resolve(__dirname, '../../docs/index.html'), 'utf8');
    assert.equal(demoHtml33, docsHtml33, 'demo/index.html and docs/index.html must remain byte-for-byte identical');
    assert.match(demoHtml33, /\.preview-dropdown \.preview-dropdown \{ top: 0; left: calc\(100% - 2px\); margin-left: 0; \}/);
    assert.match(demoHtml33, /if \(currentTreeDepth > nextDepth\)/);

    // 37. Round 34 (Hardening): cloneFromMenu race guards, WCAG 2.1 AA contrast threshold, danger/bootstrap5/muted contrast, forced-colors active states & demo dark on-primary
    assert.equal(ctrl.getContrastTextColor('#0ea5e9'), '#000000');
    assert.equal(ctrl.getContrastTextColor('#f97316'), '#000000');
    assert.equal(ctrl.getContrastTextColor('#fb7185'), '#000000');
    assert.equal(ctrl.getContrastTextColor('#4f46e5'), '#ffffff');
    assert.equal(ctrl.getContrastTextColor('#00000010'), '#000000', 'Near-transparent dark hex must composite to light and pick dark text');

    assert.match(sourceCode, /this\.cloneAbortController !== ctrl[\s\S]{0,80}this\.isSaving[\s\S]{0,80}this\.isManagingMenu/);
    assert.match(sourceCode, /async submitCreateMenu\([\s\S]{0,1600}this\.abortPendingClone\(\);/);
    assert.match(sourceCode, /async submitUpdateMenu\([\s\S]{0,1600}this\.abortPendingClone\(\);/);
    assert.match(sourceCode, /async deleteCurrentMenu\([\s\S]{0,1200}this\.abortPendingClone\(\);/);
    assert.match(cssCode, /--lmb-danger-text:\s*#b91c1c;/);
    assert.match(cssCode, /--lmb-danger-text:\s*#fca5a5;/);
    assert.match(cssCode, /--lmb-primary-text:\s*#0a58ca;/);
    assert.match(cssCode, /--lmb-text-muted:\s*#525866;/);
    assert.match(cssCode, /\.lmb-menu-option\.is-highlighted,[\s\S]{0,120}background-color:\s*Highlight;/);
    assert.match(demoHtml33, /--lmb-on-primary:\s*#082f49;/);
    assert.match(demoHtml33, /outline:\s*2px solid transparent;\s*outline-offset:\s*1px;/);
    assert.match(demoHtml33, /if \(nextTreeDepth > state\.maxDepth\)/);

    // 38. Round 35 (Sweep-6): discardServerDraft clean guard, post-delete switchMenu lock, menuContextEpoch staleness & demo WCAG AA primary buttons
    assert.match(sourceCode, /async switchMenu\(targetCode, \{ skipConfirm = false, allowDuringManage = false/);
    assert.match(sourceCode, /await this\.switchMenu\(remaining\[0\], \{ skipConfirm: true, allowDuringManage: true \}\)/);
    assert.match(sourceCode, /this\.menuContextEpoch = 0;/);
    assert.match(sourceCode, /\(this\.menuContextEpoch \|\| 0\) !== epochAtStart/);
    assert.doesNotMatch(sourceCode, /discardDraft: true[\s\S]{0,400}this\.cloneAbortController !== ctrl/);
    assert.match(demoHtml33, /--lmb-primary:\s*#047857;/);
    assert.match(demoHtml33, /--lmb-primary:\s*#0369a1;/);

    // 39. Round 35 (Hardening): live save() & discardServerDraft() execution, 0% WCAG AA sRGB contrast failure, forced-colors descendant colors, warning badge contrast & demo A11y
    const prevFetch35 = globalThis.fetch;
    const prevWin35 = globalThis.window;
    const toasts35 = [];
    const dispatched35 = [];
    const saveCtrl = new MenuBuilderController();
    saveCtrl.showToast = (msg) => toasts35.push(msg);
    saveCtrl.dispatch = (name, opts) => dispatched35.push({ name, opts });
    saveCtrl.renderMenuBar = () => {};
    saveCtrl.renderLocaleBar = () => {};
    saveCtrl.renderTree = () => {};
    saveCtrl.refreshLoadedSources = () => {};
    saveCtrl.element = { isConnected: true };
    saveCtrl.saveUrlValue = '/api/save';
    saveCtrl.csrfTokenValue = 'tok';
    saveCtrl.codeValue = 'main';
    saveCtrl.localeValue = 'en';
    saveCtrl.maxDepthValue = 4;
    saveCtrl.versionValue = 'v1';
    saveCtrl.hasDraftValue = false;
    saveCtrl.isSaving = false;
    saveCtrl.isManagingMenu = false;
    saveCtrl.dirty = true;
    saveCtrl.mutationSeq = 1;
    saveCtrl.draftSyncTimer = null;
    saveCtrl.brokenIds = new Set();
    saveCtrl.staleLabels = {};
    saveCtrl.translationsValue = {};
    saveCtrl.hasHiddenInputTarget = false;
    saveCtrl.hasSaveBtnTarget = false;
    saveCtrl.hasSaveDraftBtnTarget = false;
    saveCtrl.hasServerDraftBannerTarget = false;
    saveCtrl.hasBrokenBannerTarget = false;
    saveCtrl.hasStaleBannerTarget = false;
    saveCtrl.hasFilterPillsTarget = false;
    saveCtrl.hasDraftBannerTarget = false;
    saveCtrl.items = [{ id: 's1', type: 'custom', label: 'Saved Item', url: '/saved', children: [] }];
    saveCtrl.localeSummaries = [{ locale: 'en', itemCount: 1, savedItemCount: 0, hasDraft: false }];
    globalThis.window = { ...(prevWin35 || {}), confirm: () => true, localStorage: { setItem() {}, removeItem() {} } };
    let fetchCalls35 = 0;
    globalThis.fetch = async (_url, opts) => {
        fetchCalls35 += 1;
        const body = JSON.parse(opts.body);
        if (body.discardDraft) {
            return {
                ok: true,
                status: 200,
                json: async () => ({
                    version: 'v3',
                    hasDraft: false,
                    items: [{ id: 'live1', type: 'custom', label: 'Live Item', url: '/live', children: [] }],
                    brokenIds: [],
                    staleLabels: {},
                }),
            };
        }
        return {
            ok: true,
            status: 200,
            json: async () => ({
                version: 'v2',
                hasDraft: false,
                brokenIds: [],
                staleLabels: {},
            }),
        };
    };
    try {
        await saveCtrl.save(false, false);
        assert.equal(fetchCalls35, 1, 'Live save() must perform POST fetch');
        assert.equal(saveCtrl.versionValue, 'v2', `Live save() must update versionValue without ReferenceError (toasts=${JSON.stringify(toasts35)})`);
        assert.equal(saveCtrl.dirty, false, 'Live save() must clear dirty flag');
        assert.equal(saveCtrl.isSaving, false);
        assert.equal(dispatched35.some((d) => d.name === 'saved'), true, 'Live save() must dispatch saved event');
        assert.equal(toasts35.some((t) => /not defined/i.test(String(t))), false, 'Live save() must never toast ReferenceError');

        await saveCtrl.discardServerDraft(true);
        assert.equal(fetchCalls35, 2);
        assert.equal(saveCtrl.versionValue, 'v3', 'Live discardServerDraft() must update versionValue');
        assert.equal(saveCtrl.items[0].id, 'live1', 'Live discardServerDraft() must load live server items');
        assert.equal(saveCtrl.hasDraftValue, false);
    } finally {
        globalThis.fetch = prevFetch35;
        globalThis.window = prevWin35;
    }

    assert.match(cssCode, /\.lmb-menu-option\.is-active \* \{[\s\S]{0,120}color:\s*HighlightText;/);
    assert.match(cssCode, /\.lmb-badge-broken\s*\{[\s\S]{0,120}color:\s*#92400e;/);
    assert.match(cssCode, /\.lmb-badge-dup\s*\{[^}]*color:\s*#92400e;/);

    const demoHtml35 = fs.readFileSync(path.resolve(__dirname, '../../demo/index.html'), 'utf8');
    const docsHtml35 = fs.readFileSync(path.resolve(__dirname, '../../docs/index.html'), 'utf8');
    assert.equal(demoHtml35, docsHtml35, 'demo/index.html and docs/index.html must remain byte-for-byte identical');
    assert.match(demoHtml35, /\[data-theme="dark"\]\[data-skin="bootstrap"\]/);
    assert.match(demoHtml35, /id="toast" class="lmb-toast" role="status" aria-live="polite"/);
    assert.match(demoHtml35, /refreshedCb\?\.focus\(\);/);

    // 40. Round 36 (Hardening): forced-colors cascade order after all .is-active/.is-selected rules + draft-dot visibility, and demo WCAG AA text/hover/midnight tokens
    const forcedColorsIdx = cssCode.lastIndexOf('@media (forced-colors: active)');
    assert.ok(forcedColorsIdx > 0, '@media (forced-colors: active) block must exist in menu_builder.css');
    const beforeForcedColors = cssCode.slice(0, forcedColorsIdx);
    const forcedColorsEnd = cssCode.indexOf('\n}\n', forcedColorsIdx);
    const afterForcedColors = forcedColorsEnd > 0 ? cssCode.slice(forcedColorsEnd + 3) : '';
    for (const activeSel of [
        '.lmb-menu-option.is-highlighted',
        '.lmb-menu-option.is-active',
        '.lmb-icon-prefix-chip.is-active',
        '.lmb-icon-picker-btn.is-selected',
        '.lmb-locale-tab.is-active',
        '.lmb-filter-pill.is-active',
    ]) {
        assert.ok(beforeForcedColors.includes(activeSel), `Base rule "${activeSel}" must appear before @media (forced-colors: active)`);
        assert.equal(afterForcedColors.includes(activeSel), false, `"${activeSel}" must not appear after @media (forced-colors: active)`);
    }
    assert.match(cssCode.slice(forcedColorsIdx), /\.lmb-locale-tab\.is-active \.lmb-locale-draft-dot[\s\S]{0,160}background-color:\s*HighlightText;/);

    const demoHtml36 = fs.readFileSync(path.resolve(__dirname, '../../demo/index.html'), 'utf8');
    const docsHtml36 = fs.readFileSync(path.resolve(__dirname, '../../docs/index.html'), 'utf8');
    assert.equal(demoHtml36, docsHtml36, 'demo/index.html and docs/index.html must remain byte-for-byte identical');
    assert.match(demoHtml36, /--lmb-danger-text:\s*#b91c1c;/);
    assert.match(demoHtml36, /\.demo-pill\s*\{[^}]*color:\s*var\(--lmb-primary-text,\s*var\(--lmb-primary\)\);/);
    assert.match(demoHtml36, /\.lmb-btn-danger-ghost:hover\s*\{[^}]*color:\s*var\(--lmb-danger-text,\s*var\(--lmb-danger\)\);/);
    assert.match(demoHtml36, /\[data-skin="midnight"\] \.lmb-badge-custom\s*\{ color: #a5b4fc; \}/);
    assert.match(demoHtml36, /\[data-theme="dark"\]\[data-skin="glass"\]\s*\{[^}]*--lmb-primary-hover:\s*#a5b4fc;/);
    assert.match(demoHtml36, /\[data-skin="depth-color"\]\s*\{[^}]*--lmb-primary-hover:\s*#38bdf8;\s*--lmb-primary-text:\s*#0369a1;/);
    assert.match(demoHtml36, /\[data-theme="dark"\]\[data-skin="depth-color"\]\s*\{[^}]*--lmb-primary-text:\s*#38bdf8;/);

    // 41. Round 37 (Sweep-7): Dark-mode WCAG 2.1 SC 1.4.11 focus-visible & input focus border use --lmb-primary-text
    assert.match(cssCode, /\.lmb-input:focus,\s*\.lmb-select:focus\s*\{[^}]*border-color:\s*var\(--lmb-primary-text,\s*var\(--lmb-primary\)\);/);
    assert.match(cssCode, /\.lmb-root :focus-visible:not\(\.lmb-input\):not\(\.lmb-select\)\s*\{\s*outline:\s*2px solid var\(--lmb-primary-text,\s*var\(--lmb-primary\)\);/);

    // 42. Round 38 (Sweep-8): Dark-mode SC 1.4.11 primary >= 3.1:1 (#5b54f0), pill/badge AA contrast & demo focus border parity
    assert.match(cssCode, /--lmb-primary:\s*#5b54f0;/);
    assert.match(cssCode, /\.lmb-in-menu-pill\s*\{[^}]*color:\s*#065f46;/);
    assert.match(cssCode, /\.lmb-badge-dynamic\s*\{[^}]*color:\s*#6d28d9;/);
    const demoHtml38 = fs.readFileSync(path.resolve(__dirname, '../../demo/index.html'), 'utf8');
    const docsHtml38 = fs.readFileSync(path.resolve(__dirname, '../../docs/index.html'), 'utf8');
    assert.equal(demoHtml38, docsHtml38, 'demo/index.html and docs/index.html must remain byte-for-byte identical');
    assert.match(demoHtml38, /--lmb-primary:\s*#5b54f0;/);
    assert.match(demoHtml38, /\.lmb-input:focus,\s*\.lmb-select:focus\s*\{[^}]*border-color:\s*var\(--lmb-primary-text,\s*var\(--lmb-primary\)\);/);

    // 43. Round 39 (Hardening): save/discard AbortController + saved snapshot payload, reduced-motion scrollIntoView, ARIA/focus fixes, hidden-item & control-border WCAG AA, and demo A11y
    const prevFetch39 = globalThis.fetch;
    const prevWin39 = globalThis.window;
    const toasts39 = [];
    const dispatched39 = [];
    const save39 = new MenuBuilderController();
    save39.showToast = (msg) => toasts39.push(msg);
    save39.dispatch = (name, opts) => dispatched39.push({ name, opts });
    save39.renderMenuBar = () => {};
    save39.renderLocaleBar = () => {};
    save39.renderTree = () => {};
    save39.refreshLoadedSources = () => {};
    save39.element = { isConnected: true };
    save39.saveUrlValue = '/api/save';
    save39.csrfTokenValue = 'tok';
    save39.codeValue = 'main';
    save39.localeValue = 'en';
    save39.maxDepthValue = 4;
    save39.versionValue = 'v1';
    save39.hasDraftValue = false;
    save39.isSaving = false;
    save39.isManagingMenu = false;
    save39.dirty = true;
    save39.mutationSeq = 1;
    save39.draftSyncTimer = null;
    save39.brokenIds = new Set();
    save39.staleLabels = {};
    save39.translationsValue = {};
    save39.hasHiddenInputTarget = false;
    save39.hasSaveBtnTarget = false;
    save39.hasSaveDraftBtnTarget = false;
    save39.hasServerDraftBannerTarget = false;
    save39.hasBrokenBannerTarget = false;
    save39.hasStaleBannerTarget = false;
    save39.hasFilterPillsTarget = false;
    save39.hasDraftBannerTarget = false;
    save39.items = [{ id: 'orig1', type: 'custom', label: 'Original', url: '/orig', children: [] }];
    save39.localeSummaries = [{ locale: 'en', itemCount: 1, savedItemCount: 0, hasDraft: false }];
    globalThis.window = { ...(prevWin39 || {}), confirm: () => true, localStorage: { setItem() {}, removeItem() {} } };
    let sawSignal39 = false;
    globalThis.fetch = async (_url, opts) => {
        sawSignal39 = opts?.signal instanceof AbortSignal;
        // Mutate live items while save() is in flight to verify 'saved' event dispatches the saved snapshot
        save39.items = [{ id: 'mutated_inflight', type: 'custom', label: 'Unsaved Edit', url: '/unsaved', children: [] }];
        save39.mutationSeq++;
        return {
            ok: true,
            status: 200,
            json: async () => ({ version: 'v2', hasDraft: false, brokenIds: [], staleLabels: {} }),
        };
    };
    try {
        await save39.save(false, false);
        assert.equal(sawSignal39, true, 'save() must pass tracked AbortSignal to fetch()');
        const savedEvt = dispatched39.find((d) => d.name === 'saved');
        assert.ok(savedEvt, 'save() must dispatch saved event');
        assert.equal(savedEvt.opts.detail.items[0].id, 'orig1', 'saved event must emit savedItemsAtStart snapshot, not unsaved in-flight mutations');

        // AbortError during discardServerDraft must not toast an error
        globalThis.fetch = async (_url, opts) => {
            assert.ok(opts?.signal instanceof AbortSignal, 'discardServerDraft() must pass tracked AbortSignal to fetch()');
            const abortErr = new Error('Aborted');
            abortErr.name = 'AbortError';
            throw abortErr;
        };
        toasts39.length = 0;
        await save39.discardServerDraft(false);
        assert.equal(toasts39.length, 0, 'AbortError in discardServerDraft() must not display error toast');
    } finally {
        globalThis.fetch = prevFetch39;
        globalThis.window = prevWin39;
    }

    assert.match(sourceCode, /prefers-reduced-motion: reduce[\s\S]{0,140}behavior:\s*reducedMotion \? 'auto' : 'smooth'/);
    assert.match(sourceCode, /role="alert" data-menu-form-error/);
    assert.match(sourceCode, /input\.setAttribute\('aria-invalid', 'true'\)/);
    assert.match(sourceCode, /data-pick-icon="\$\{this\.escapeAttr\(iconName\)\}" aria-pressed="/);
    assert.match(sourceCode, /<nav class="lmb-preview-navbar" aria-label="/);
    assert.match(sourceCode, /this\.contextMenuTarget\.style\.left = '0px';/);
    assert.match(sourceCode, /restoreSwitcherFocus = false/);

    assert.doesNotMatch(cssCode, /\.lmb-node-card\.is-hidden-item > \.lmb-node-row\s*\{\s*opacity:\s*0\.56;/);
    assert.match(cssCode, /--lmb-control-border:\s*#858d99;/);
    assert.match(cssCode, /--lmb-control-border:\s*#64748b;/);
    assert.match(cssCode, /\.lmb-dirty-badge\s*\{[^}]*color:\s*#92400e;/);
    assert.match(cssCode, /\.lmb-diff-chip\.is-changed\s*\{\s*color:\s*#92400e;/);
    assert.match(cssCode.slice(forcedColorsIdx), /\.lmb-locale-draft-dot\s*\{\s*background-color:\s*Highlight;\s*forced-color-adjust:\s*none;/);
    assert.match(cssCode.slice(forcedColorsIdx), /\.lmb-node-card\.is-match-highlight,\s*\.lmb-node-card\.is-just-moved\s*\{\s*outline:\s*2px solid Highlight;/);

    const demoHtml39 = fs.readFileSync(path.resolve(__dirname, '../../demo/index.html'), 'utf8');
    const docsHtml39 = fs.readFileSync(path.resolve(__dirname, '../../docs/index.html'), 'utf8');
    assert.equal(demoHtml39, docsHtml39, 'demo/index.html and docs/index.html must remain byte-for-byte identical');
    assert.doesNotMatch(demoHtml39, /\.lmb-node-card\.is-hidden-item > \.lmb-node-row\s*\{\s*opacity:\s*0\.56;/);
    assert.match(demoHtml39, /@media \(forced-colors: active\)/);
    assert.match(demoHtml39, /@media \(prefers-reduced-motion: reduce\)/);
    assert.match(demoHtml39, /function openDemoModal\(/);
    assert.match(demoHtml39, /more menus — refine your search/);

    // 44. Round 40 (Sweep-9): Built-in extra numeric 0 preservation, trimmed preview banners, ROLE_USER/PUBLIC_ACCESS preview, synchronous change hiddenInput sync & warm-sand AA text token
    ctrl.sourceMap = ctrl.sourceMap || new Map();
    const zeroEditorHtml = ctrl.renderInlineEditorHTML({
        id: 'z1',
        type: 'custom',
        label: 'Zero',
        url: '/z',
        target: '_self',
        badgeVariant: 'new',
        visible: true,
        roles: [],
        attributes: {},
        extra: { description: 0, bannerTitle: 0, bannerText: 0, bannerCta: 0, bannerUrl: '0' },
        children: [],
    }, { isFirst: true, isLast: true, canOutdent: false, canIndent: false }, 1);
    assert.match(zeroEditorHtml, /data-extra-field="description" value="0"/);
    assert.match(zeroEditorHtml, /data-extra-field="bannerTitle" value="0"/);
    assert.match(zeroEditorHtml, /data-extra-field="bannerText" value="0"/);
    assert.match(zeroEditorHtml, /data-extra-field="bannerCta"[^>]*value="0"/);
    assert.match(zeroEditorHtml, /data-editor-section="mega" open/);
    assert.match(sourceCode, /roles\.includes\('ROLE_USER'\)/);
    assert.match(sourceCode, /roles\.includes\('PUBLIC_ACCESS'\)/);
    assert.match(sourceCode, /if \(evt === 'change'\)\s*\{\s*this\.syncHiddenInput\(\);/);
    assert.match(demoHtml39, /\[data-skin="warm-sand"\][\s\S]{0,300}--lmb-primary-text:\s*#9a3412;/);

    // 45. Round 41 (Sweep-10): Numeric 0 badge/url/label parity, whitespace-only badge suppression, boolean false extra parity & missing preview_title key fix
    const r41Sanitized = ctrl.sanitizeImportedTree([
        { id: 'n0', type: 'custom', label: 0, url: 0, badge: 0, badgeVariant: 'info', visible: true, extra: { description: false, bannerImage: 0 } },
        { id: 'n42', type: 'custom', label: 'Count', url: '/count', badge: 42, visible: true },
    ], 1, 3);
    assert.equal(r41Sanitized[0].label, '0');
    assert.equal(r41Sanitized[0].url, '0');
    assert.equal(r41Sanitized[0].badge, '0');
    assert.equal(r41Sanitized[1].badge, '42');

    assert.match(ctrl.renderBadgeHTML({ badge: 0, badgeVariant: 'info' }), />0<\/span>/);
    assert.equal(ctrl.renderBadgeHTML({ badge: '   ', badgeVariant: 'new' }), '');
    assert.equal(ctrl.displayLabel({ type: 'custom', label: 0 }), '0');

    const r41Filter = ctrl.computeCombinedFilter([{ id: 'z0', type: 'custom', label: 0, url: '', visible: true, children: [] }], '0', 'all');
    assert.equal(r41Filter.matchIds.has('z0'), true);
    const r41Diff = ctrl.computeTreeDiff(
        [{ id: 'd0', type: 'custom', label: 0, url: 0, badge: 0, visible: true, children: [] }],
        [{ id: 'd0', type: 'custom', label: '0', url: '0', badge: '0', visible: true, children: [] }],
    );
    assert.equal(r41Diff.changed, 0);

    const falseExtraEditorHtml = ctrl.renderInlineEditorHTML({
        id: 'fe1',
        type: 'custom',
        label: 'FalseExtra',
        url: 0,
        badge: 0,
        target: '_self',
        badgeVariant: 'new',
        visible: true,
        roles: [],
        attributes: {},
        extra: { description: false, bannerTitle: false, bannerText: false, bannerUrl: false, bannerCta: false, bannerImage: 0 },
        children: [],
    }, { isFirst: true, isLast: true, canOutdent: false, canIndent: false }, 1);
    assert.match(falseExtraEditorHtml, /data-field="url" value="0"/);
    assert.match(falseExtraEditorHtml, /data-field="badge" value="0"/);
    assert.match(falseExtraEditorHtml, /data-extra-field="description" value=""/);
    assert.match(falseExtraEditorHtml, /data-extra-field="bannerTitle" value=""/);
    assert.match(falseExtraEditorHtml, /data-extra-field="bannerImage"[^>]*value="0"/);
    assert.doesNotMatch(falseExtraEditorHtml, /value="false"/);
    assert.doesNotMatch(falseExtraEditorHtml, /data-editor-section="advanced" open/);
    assert.doesNotMatch(sourceCode, /'preview_title'/);

    // 46. Round 42 (Sweep-11): isSafeUrl ?query & backslash parity, schedule fractional-seconds regex, aria-invalid cleanup & demo maxDepth history pruning
    assert.equal(ctrl.isSafeUrl('?page=2', { allowRelative: true, allowMailtoTel: false, allowFragmentOnly: false }), false);
    assert.equal(ctrl.isSafeUrl('?page=2', { allowRelative: true, allowMailtoTel: false, allowFragmentOnly: true }), true);
    assert.equal(ctrl.isSafeUrl('foo\\bar'), false);
    assert.equal(ctrl.isSafeUrl('foo\\bar/baz'), false);
    assert.equal(ctrl.parseScheduleDate('2026-06-01T12:00.500'), null);
    assert.notEqual(ctrl.parseScheduleDate('2026-06-01T12:00:00.500'), null);
    const r42Sanitized = ctrl.sanitizeImportedTree([
        { id: 's1', type: 'custom', label: 'S', url: '/s', visibleFrom: '2026-06-01T12:00.500', visibleUntil: '2026-06-01T12:00:00.500' },
    ], 1, 3);
    assert.equal(r42Sanitized[0].visibleFrom, null);
    assert.equal(r42Sanitized[0].visibleUntil, '2026-06-01T12:00:00.500');
    assert.match(sourceCode, /input\.classList\.remove\('is-invalid'\);\s*input\.removeAttribute\('aria-invalid'\);/);
    assert.match(sourceCode, /targetInput\.classList\.remove\('is-invalid'\);\s*targetInput\.removeAttribute\('aria-invalid'\);/);
    const demoHtml42 = fs.readFileSync(path.resolve(__dirname, '../../demo/index.html'), 'utf8');
    const docsHtml42 = fs.readFileSync(path.resolve(__dirname, '../../docs/index.html'), 'utf8');
    assert.equal(demoHtml42, docsHtml42);
    assert.match(demoHtml42, /state\.history = state\.history\.filter\(fitsDepth\);/);
    assert.match(demoHtml42, /state\.future = state\.future\.filter\(fitsDepth\);/);

    // 47. Round 43 (Sweep-12): HTML-entity URL parity, fractional-second schedule comparison, reserved menu code slug, modal/import guards & demo polish
    assert.equal(ctrl.isSafeUrl('&#106;avascript:alert(1)'), false);
    assert.equal(ctrl.isSafeUrl('javascript&colon;alert(1)'), false);
    assert.equal(ctrl.isSafeUrl('mailto&colon;a@b'), false);
    assert.equal(ctrl.isSafeUrl('&#35;javascript:1'), false);
    assert.equal(ctrl.isSafeUrl('&#47;javascript:1'), false);
    assert.equal(ctrl.isSafeUrl('mailto:a@b'), true);
    assert.ok(ctrl.parseScheduleDate('2026-06-15T10:00:00.500') > ctrl.parseScheduleDate('2026-06-15T10:00:00.100'));
    assert.equal(ctrl.slugifyMenuCode('Con'), 'con_menu');
    assert.equal(ctrl.slugifyMenuCode('AUX'), 'aux_menu');
    assert.match(sourceCode, /candidate\.length > 2048/);
    assert.match(sourceCode, /this\.activeUtilityModalType = modalType;/);
    assert.match(sourceCode, /this\.importSeq = importSeq;/);
    assert.match(sourceCode, /clearActiveFilterForInsertion\(/);
    assert.doesNotMatch(demoHtml42, /--lmb-success:/);
    assert.match(demoHtml42, /aria-label="Clear selection"/);
    assert.match(demoHtml42, /aria-expanded', 'false'/);

    // 48. Round 44 (Sweep-13): Stability audit — clean-snapshot Undo/Redo dirty tracking, healthHistory restoration, cleanBrokenItems nested count, duplicate health copy, selectMode reset, CSS & i18n
    const stabCtrl = new MenuBuilderController();
    const stabToasts = [];
    stabCtrl.showToast = (msg) => stabToasts.push(msg);
    stabCtrl.renderTree = () => {};
    stabCtrl.renderDraftBanner = () => {};
    stabCtrl.clearLocalDraft = () => {};
    stabCtrl.restoreTreeFocus = () => {};
    stabCtrl.highlightMovedNode = () => {};
    stabCtrl.cancelDrag = () => {};
    stabCtrl.closeMenuSwitcher = () => {};
    stabCtrl.closeContextMenu = () => {};
    stabCtrl.closeMoveModal = () => {};
    stabCtrl.closeUtilityModal = () => {};
    stabCtrl.closeIconPickerState = () => {};
    stabCtrl.translationsValue = {};
    stabCtrl.hasTreeRootTarget = false;
    stabCtrl.hasSelectModeBtnTarget = false;
    stabCtrl.hasTreeSearchInputTarget = false;
    stabCtrl.history = [];
    stabCtrl.future = [];
    stabCtrl.healthHistory = [];
    stabCtrl.healthFuture = [];
    stabCtrl.selectedIds = new Set();
    stabCtrl.collapsedIds = new Set();
    stabCtrl.items = [
        { id: 'bp1', type: 'cat', entityId: '1', label: 'Broken Parent', url: '/bp', visible: true, children: [
            { id: 'bc1', type: 'cat', entityId: '2', label: 'Broken Child', url: '/bc', visible: true, children: [] },
        ] },
    ];
    stabCtrl.brokenIds = new Set(['bp1', 'bc1']);
    stabCtrl.staleLabels = { bp1: { current: 'Broken Parent', source: 'Fresh Parent' } };
    stabCtrl.cleanSnapshotJson = JSON.stringify(stabCtrl.items);
    stabCtrl.dirty = false;
    stabCtrl.mutationSeq = 0;

    // Duplicate propagates brokenIds & staleLabels to copy
    stabCtrl.duplicateNodeById('bp1');
    assert.equal(stabCtrl.items.length, 2);
    const dupId = stabCtrl.items[1].id;
    assert.equal(stabCtrl.brokenIds.has(dupId), true, 'Duplicated broken node must inherit brokenIds');
    assert.equal(stabCtrl.staleLabels[dupId]?.source, 'Fresh Parent', 'Duplicated stale node must inherit staleLabels');

    // Undo back to cleanSnapshotJson resets dirty = false and restores original health snapshot
    const prevDoc44 = globalThis.document;
    globalThis.document = { activeElement: null };
    try {
        stabCtrl.undo();
        assert.equal(stabCtrl.dirty, false, 'Undoing back to clean snapshot must clear dirty flag');
        assert.equal(stabCtrl.brokenIds.has('bp1'), true);
        assert.equal(stabCtrl.brokenIds.has(dupId), false);

        // Undo after wiping brokenIds/staleLabels (like Import/Clone) restores them
        stabCtrl.pushHistory();
        stabCtrl.items = [];
        stabCtrl.brokenIds.clear();
        stabCtrl.staleLabels = {};
        stabCtrl.undo();
        assert.equal(stabCtrl.dirty, false);
        assert.equal(stabCtrl.brokenIds.has('bp1'), true);
        assert.equal(stabCtrl.brokenIds.has('bc1'), true);
        assert.equal(stabCtrl.staleLabels.bp1?.source, 'Fresh Parent');
    } finally {
        globalThis.document = prevDoc44;
    }

    // cleanBrokenItems counts nested broken descendants inside a broken parent
    stabToasts.length = 0;
    stabCtrl.cleanBrokenItems();
    assert.equal(stabCtrl.items.length, 0);
    assert.match(stabToasts[0] || '', /^2 /, 'cleanBrokenItems must count nested broken children too');

    // resetTransientUiState clears selectMode
    stabCtrl.selectMode = true;
    stabCtrl.resetTransientUiState();
    assert.equal(stabCtrl.selectMode, false);

    // Static checks: no broken draft_discard_btn, invalid-input save guard, Form Mode dirtyBadge guard, CSS dark color-scheme & toast cap, demo parity
    assert.doesNotMatch(sourceCode, /'draft_discard_btn'/);
    assert.match(sourceCode, /'discard_server_draft_confirm'/);
    assert.match(sourceCode, /'menu_name_required'/);
    assert.match(sourceCode, /this\.t\('indent',/);
    assert.match(sourceCode, /\.lmb-node-editor \.is-invalid/);
    assert.match(sourceCode, /const showDirty = this\.dirty && Boolean\(this\.saveUrlValue\) && !this\.hasHiddenInputTarget;/);

    const css44 = fs.readFileSync(path.resolve(__dirname, '../../assets/styles/menu_builder.css'), 'utf8');
    assert.match(css44, /color-scheme:\s*dark;/);
    assert.match(css44, /\.lmb-toast[\s\S]{0,160}max-width:/);

    const demoHtml44 = fs.readFileSync(path.resolve(__dirname, '../../demo/index.html'), 'utf8');
    const docsHtml44 = fs.readFileSync(path.resolve(__dirname, '../../docs/index.html'), 'utf8');
    assert.equal(demoHtml44, docsHtml44);
    assert.match(demoHtml44, /cleanSnapshotJson/);
    assert.match(demoHtml44, /\$\{!canIndent \? 'disabled' : ''\}/);

    // 48. Round 45: saveAbortController ownership, epochAtStart guards, confirmAction helper, submitUpdateMenu force bool coercion, and Demo modal/button A11y
    assert.match(sourceCode, /this\.saveAbortController = ctrl;/);
    assert.match(sourceCode, /if \(this\.saveAbortController === ctrl\) \{/);
    assert.match(sourceCode, /confirmAction\(message\)/);
    assert.match(sourceCode, /async submitUpdateMenu\([\s\S]{0,1600}const force = forceOverwrite === true;/);
    assert.match(demoHtml44, /if \(!modal\.classList\.contains\('is-open'\)\) return;/);
    assert.match(demoHtml44, /if \(!modalEl \|\| !modalEl\.classList\.contains\('is-open'\)\) return;/);
    assert.match(demoHtml44, /<button type="button" class="preview-nav-link">/);
    assert.doesNotMatch(demoHtml44, /<span class="preview-nav-link" role="button"/);

    // 49. Round 46: zero raw window.confirm outside confirmAction(), fail-closed discardServerDraft, updateMenuAbortController ownership, demo Object.hasOwn & modal stacking guard
    const rawConfirmMatches = sourceCode.match(/window\.confirm\s*\(/g) || [];
    assert.equal(rawConfirmMatches.length, 1, 'Only confirmAction() may invoke window.confirm() directly');
    assert.match(sourceCode, /if \(!force && !this\.confirmAction\(this\.t\('discard_server_draft_confirm'/);
    assert.match(sourceCode, /this\.updateMenuAbortController = ctrl;/);
    assert.match(sourceCode, /if \(this\.updateMenuAbortController === ctrl\) \{/);
    assert.match(demoHtml44, /Object\.hasOwn\(ICONS, item\.icon\)/);
    assert.match(demoHtml44, /const existingOpen = document\.querySelector\('\.lmb-modal-backdrop\.is-open'\);/);

    // 50. Round 47: catch isConnected guards on lockServerIcon/deleteCurrentMenu, direct draft_mode_badge key & guarded demo confirm()
    assert.doesNotMatch(sourceCode, /this\.t\('server_draft_badge'/);
    assert.match(sourceCode, /if \(err\?\.name !== 'AbortError' && this\.element\.isConnected\) \{\s*this\.showToast\(err\.message \|\| this\.t\('icon_lock_error'/);
    assert.match(sourceCode, /if \(err\?\.name !== 'AbortError' && this\.element\.isConnected\) \{\s*this\.showToast\(err\.message \|\| this\.t\('save_error', 'Kaydedilirken bir hata oluştu'\)\);\s*\}\s*\}\s*finally \{\s*this\.releaseAbortController\(ctrl\);\s*if \(this\.deleteMenuAbortController === ctrl\) \{\s*this\.deleteMenuAbortController = null;\s*this\.isManagingMenu = false;\s*if \(deleteBtn/);
    assert.match(demoHtml44, /typeof window !== 'undefined' && typeof window\.confirm === 'function' && window\.confirm\('Clear all items/);

    // 51. Round 48: Twig draft_mode_badge key alignment, in-flight icon lock disabled button & deleteCurrentMenu failed-switch context cleanup
    const componentTwig48 = fs.readFileSync(path.resolve(__dirname, '../../templates/components/menu_builder.html.twig'), 'utf8');
    assert.match(componentTwig48, /draft_mode_badge:\s*'draft_mode_badge'\|trans/);
    assert.doesNotMatch(componentTwig48, /server_draft_badge:/);
    assert.match(sourceCode, /const isLocking = Boolean\(this\.inFlightIconLocks\?\.has\(name\)\);/);
    assert.match(sourceCode, /const fallbackCode = remaining\[0\];/);

    // 52. Round 49: lockServerIcon finally refreshes mounted editor slot & deleteCurrentMenu failed-switch toast preserves load_error
    assert.match(sourceCode, /this\.inFlightIconLocks\.delete\(name\);\s*this\.releaseAbortController\(ctrl\);\s*if \(this\.element\.isConnected && this\.hasTreeRootTarget\)/);
    assert.match(sourceCode, /\$\{this\.t\('menu_deleted_toast', 'Menü silindi'\)\} — \$\{this\.t\('load_error', 'Yükleme başarısız oldu'\)\}/);

    // 53. Round 50: O(depth) indexed isDescendant, rAF-coalesced onPointerMove & GPU translate3d moveGhost with transformed-ancestor origin compensation
    const perfCtrl50 = Object.create(MenuBuilderController.prototype);
    perfCtrl50.items = [
        {
            id: 'r1',
            type: 'custom',
            label: 'Root 1',
            url: '/r1',
            children: [
                {
                    id: 'c1',
                    type: 'custom',
                    label: 'Child 1',
                    url: '/c1',
                    children: [
                        { id: 'gc1', type: 'custom', label: 'Grandchild 1', url: '/gc1', children: [] },
                    ],
                },
            ],
        },
        { id: 'r2', type: 'custom', label: 'Root 2', url: '/r2', children: [] },
    ];
    perfCtrl50.treeIndex = perfCtrl50.buildTreeIndex(perfCtrl50.items);
    assert.equal(perfCtrl50.isDescendant('r1', perfCtrl50.items[0]), true);
    assert.equal(perfCtrl50.isDescendant('c1', perfCtrl50.items[0]), true);
    assert.equal(perfCtrl50.isDescendant('gc1', perfCtrl50.items[0]), true);
    assert.equal(perfCtrl50.isDescendant('r2', perfCtrl50.items[0]), false);
    assert.equal(perfCtrl50.isDescendant('r1', perfCtrl50.items[1]), false);
    assert.equal(perfCtrl50.isDescendant('r1', null), false);

    const prevWin50 = globalThis.window;
    globalThis.window = { innerWidth: 1280, innerHeight: 800 };
    try {
        const ghostStub50 = { style: {} };
        perfCtrl50.dragState = {
            ghost: ghostStub50,
            ghostOriginX: 100,
            ghostOriginY: 50,
        };
        perfCtrl50.moveGhost(300, 200);
        assert.equal(ghostStub50.style.transform, 'translate3d(214px, 132px, 0)');
    } finally {
        globalThis.window = prevWin50;
    }

    assert.match(sourceCode, /const \{ clientX, clientY \} = this\.lastPointerEvent;\s*this\.moveGhost\(clientX, clientY\);\s*this\.updateAutoScroll\(clientY\);\s*this\.evaluateDropTarget\(clientX, clientY\);/);
    assert.match(css44, /\.lmb-drag-ghost\s*\{\s*position:\s*fixed;\s*top:\s*0;\s*left:\s*0;[\s\S]{0,120}will-change:\s*transform;/);

    // 54. Round 51: JS isSafeUrl() blocks backslash-authority and empty-authority parser-differential URLs
    assert.equal(perfCtrl50.isSafeUrl('https://trusted.com\\@evil.com/path'), false);
    assert.equal(perfCtrl50.isSafeUrl('http://trusted.com\\evil.com'), false);
    assert.equal(perfCtrl50.isSafeUrl('https:///evil.com'), false);
    assert.equal(perfCtrl50.isSafeUrl('http:///evil.com'), false);
    assert.equal(perfCtrl50.isSafeUrl('https://example.com'), true);
    assert.equal(perfCtrl50.isSafeUrl('https://example.com:8443/path?a=1#b'), true);
    assert.equal(perfCtrl50.isSafeUrl('https://example.com/a\\b'), true);

    // 55. Round 52: sanitizeImportedTree rejects non-finite numbers & non-primitive entityIds, and demo/docs index.html enforces full URL entity/authority parity
    perfCtrl50.maxDepthValue = 4;
    perfCtrl50.extraFieldsValue = {};
    perfCtrl50.translationsValue = {};
    const sanitized52 = perfCtrl50.sanitizeImportedTree([
        {
            id: 'imp_obj',
            type: 'product',
            label: 'Obj Entity',
            url: '/p',
            entityId: { bad: 1 },
            routeParams: { ok: 42, nanVal: Number.NaN, infVal: Number.POSITIVE_INFINITY },
            extra: { count: 7, negInf: Number.NEGATIVE_INFINITY },
        },
        {
            id: 'imp_bool',
            type: 'product',
            label: 'Bool Entity',
            url: '/p2',
            entityId: false,
        },
        {
            id: 'imp_nan',
            type: 'product',
            label: 'NaN Entity',
            url: '/p3',
            entityId: Number.NaN,
        },
        {
            id: 'imp_num',
            type: 'product',
            label: 'Numeric Entity',
            url: '/p4',
            entityId: 99,
        },
    ], 4, 50);
    assert.equal(sanitized52[0].entityId, null, 'Object entityId must not coerce to "[object Object]"');
    assert.deepEqual(sanitized52[0].routeParams, { ok: 42 }, 'NaN and Infinity must be stripped from routeParams');
    assert.deepEqual(sanitized52[0].extra, { count: 7 }, '-Infinity must be stripped from extra');
    assert.equal(sanitized52[1].entityId, null, 'Boolean entityId must not coerce to "false"');
    assert.equal(sanitized52[2].entityId, null, 'NaN entityId must not coerce to "NaN"');
    assert.equal(sanitized52[3].entityId, '99', 'Finite numeric entityId must normalize to string');

    const demoHtml52 = fs.readFileSync(path.resolve(__dirname, '../../demo/index.html'), 'utf8');
    const docsHtml52 = fs.readFileSync(path.resolve(__dirname, '../../docs/index.html'), 'utf8');
    assert.equal(demoHtml52, docsHtml52, 'demo/index.html and docs/index.html must stay byte-for-byte identical');
    assert.match(demoHtml52, /function decodeHtmlEntitiesForUrl\(/);
    assert.match(demoHtml52, /\^https\?:\\\/\\\/\[\^\/\?#\\\\\]\+\(\?:\[\/\?#\]\|\$\)\/i/);

    // 56. Round 53: computeTreeDiff null/depth resilience, exportJson filename sanitization, invalid schedule rejection & demo prototype/entity parity
    const ctrl53 = Object.create(MenuBuilderController.prototype);
    ctrl53.translationsValue = {};
    let deepOlder53 = [{ id: 'deep_leaf', type: 'custom', label: 'Leaf', url: '/leaf', visible: true, children: [] }];
    for (let d = 0; d < 16; d += 1) {
        deepOlder53 = [{ id: `d_${d}`, type: 'custom', label: `Level ${d}`, url: `/l${d}`, visible: true, children: deepOlder53 }];
    }
    const diffRes53 = ctrl53.computeTreeDiff(
        [null, 'bad', ['array'], ...deepOlder53],
        [{ id: 'd_15', type: 'custom', label: 'Level 15 Updated', url: '/l15', visible: true, children: [] }],
    );
    assert.equal(diffRes53.changed, 1);
    assert.ok(diffRes53.removed > 0);

    const prevUrl53 = globalThis.URL;
    const prevBlob53 = globalThis.Blob;
    const prevDoc53 = globalThis.document;
    let capturedDownload53 = '';
    try {
        globalThis.Blob = class {
            constructor(parts) {
                this.parts = parts;
            }
        };
        globalThis.URL = Object.assign(function URL(...args) {
            return new prevUrl53(...args);
        }, {
            createObjectURL: () => 'blob:lmb-test',
            revokeObjectURL: () => {},
        });
        const anchor53 = {
            href: '',
            download: '',
            click() {
                capturedDownload53 = this.download;
            },
            remove() {},
        };
        globalThis.document = {
            createElement: () => anchor53,
            body: { appendChild() {} },
        };
        ctrl53.codeValue = '../weird/menu code!';
        ctrl53.localeValue = 'tr/../../en';
        ctrl53.menuTitle = 'Export Test';
        ctrl53.maxDepthValue = 4;
        ctrl53.items = [];
        ctrl53.exportJson();
        assert.equal(capturedDownload53, 'menu-_weird_menu_code_-tr_en.json');
    } finally {
        globalThis.URL = prevUrl53;
        globalThis.Blob = prevBlob53;
        globalThis.document = prevDoc53;
    }

    assert.match(sourceCode, /rawCurrentVal !== '' && !this\.parseScheduleDate\(rawCurrentVal, field === 'visibleUntil'\)/);
    assert.match(sourceCode, /if \(typeof payload\.name === 'string' && payload\.name\.trim\(\) !== ''\)\s*\{\s*this\.menuTitle = payload\.name\.trim\(\);\s*\}/);

    const demoHtml53 = fs.readFileSync(path.resolve(__dirname, '../../demo/index.html'), 'utf8');
    const docsHtml53 = fs.readFileSync(path.resolve(__dirname, '../../docs/index.html'), 'utf8');
    assert.equal(demoHtml53, docsHtml53, 'demo/index.html and docs/index.html must remain byte-for-byte identical after Round 53');
    assert.match(demoHtml53, /Object\.hasOwn\(ICONS,\s*item\.icon\)/);
    assert.match(demoHtml53, /Object\.hasOwn\(TYPE_META,\s*item\.type\)/);
    assert.match(demoHtml53, /colon\|tab\|newline\|sol\|bsol\|num\|quest/);
    assert.match(demoHtml53, /Math\.max\(1,\s*hoveredRect\.height\)/);

    // 57. Round 54: normalizeNodeMaps deduplicates colliding/invalid IDs, strips unsafe URLs & bounds depth; demo/docs GPU translate3d drag engine parity
    const ctrl54 = Object.create(MenuBuilderController.prototype);
    const norm54 = ctrl54.normalizeNodeMaps([
        { id: 'dup_id', type: 'custom', label: 'First', url: '/ok' },
        { id: 'dup_id', type: 'custom', label: 'Second Duplicate', url: 'javascript:alert(1)' },
        { id: '<script>bad</script>', type: 'custom', label: 'Bad ID', url: 'https://trusted.com\\@evil.com/p' },
    ]);
    assert.equal(norm54.length, 3);
    assert.equal(norm54[0].id, 'dup_id');
    assert.equal(norm54[0].url, '/ok');
    assert.notEqual(norm54[1].id, 'dup_id', 'Colliding duplicate node IDs in normalizeNodeMaps must be regenerated');
    assert.match(norm54[1].id, /^item_[a-z0-9]+$/i);
    assert.equal(norm54[1].url, '', 'Unsafe javascript: URL must be stripped in normalizeNodeMaps');
    assert.match(norm54[2].id, /^item_[a-z0-9]+$/i, 'Invalid XSS node ID must be replaced with a safe generated ID');
    assert.equal(norm54[2].url, '', 'Backslash authority-confusion URL must be stripped in normalizeNodeMaps');

    let deepNorm54 = [{ id: 'leaf_deep', type: 'custom', label: 'Deep', url: '/d', children: [] }];
    for (let lvl = 0; lvl < 15; lvl += 1) {
        deepNorm54 = [{ id: `lvl_${lvl}`, type: 'custom', label: `L${lvl}`, url: '/', children: deepNorm54 }];
    }
    const clampedNorm54 = ctrl54.normalizeNodeMaps(deepNorm54);
    const measureDepth54 = (nodes) => (!nodes.length ? 0 : 1 + Math.max(0, ...nodes.map((n) => measureDepth54(n.children || []))));
    assert.equal(measureDepth54(clampedNorm54), 12, 'normalizeNodeMaps must cap tree depth at 12');

    const demoHtml54 = fs.readFileSync(path.resolve(__dirname, '../../demo/index.html'), 'utf8');
    const docsHtml54 = fs.readFileSync(path.resolve(__dirname, '../../docs/index.html'), 'utf8');
    assert.equal(demoHtml54, docsHtml54, 'demo/index.html and docs/index.html must stay byte-for-byte identical after Round 54');
    assert.match(demoHtml54, /translate3d\(\$\{tx\}px,\s*\$\{ty\}px,\s*0\)\s*rotate\(1deg\)/);
    assert.match(demoHtml54, /document\.elementFromPoint\(clientX,\s*clientY\)/);
    assert.match(demoHtml54, /handle\.setPointerCapture\?\.\(e\.pointerId\)/);

    // 58. Round 55: HTML5 leading-zero/semicolon-less entity URL parity, same-origin API fetch guard, single-pass diagnostics & stack-safe depth
    const ctrl55 = Object.create(MenuBuilderController.prototype);
    assert.equal(ctrl55.isSafeUrl('javascript&#000000058;alert(1)'), false);
    assert.equal(ctrl55.isSafeUrl('javascript&#000000058alert(1)'), false);
    assert.equal(ctrl55.isSafeUrl('javascript&#x000000003a;alert(1)'), false);
    assert.equal(ctrl55.isSafeUrl('javascript&#x000000003a(1)'), false);
    assert.equal(ctrl55.isSafeUrl('&#00000047&#00000047evil.example/p'), false);
    assert.doesNotThrow(() => ctrl55.isSafeUrl('https://example.com/?x=&#99999999999;&y=&#xD800;'));

    const prevWin55 = globalThis.window;
    const prevFetch55 = globalThis.fetch;
    let fetchCalled55 = 0;
    try {
        globalThis.window = { location: { origin: 'https://admin.example.com' } };
        globalThis.fetch = async () => {
            fetchCalled55 += 1;
            return { ok: true, status: 200, json: async () => ({ status: 'ok' }) };
        };
        assert.equal(ctrl55.resolveSameOriginApiUrl('/_liveux/menu-builder/save'), '/_liveux/menu-builder/save');
        assert.equal(ctrl55.resolveSameOriginApiUrl('https://admin.example.com/_liveux/menu-builder/save?x=1'), '/_liveux/menu-builder/save?x=1');
        assert.equal(ctrl55.resolveSameOriginApiUrl('https://attacker.example/steal'), null);
        assert.equal(ctrl55.resolveSameOriginApiUrl('//attacker.example/steal'), null);
        assert.equal(ctrl55.resolveSameOriginApiUrl('/\\attacker.example/steal'), null);
        assert.equal(ctrl55.resolveSameOriginApiUrl('https://admin.example.com\\@attacker.example/steal'), null);
        assert.equal(ctrl55.resolveSameOriginApiUrl('javascript:alert(1)'), null);

        const saveGuardCtrl = Object.create(MenuBuilderController.prototype);
        saveGuardCtrl.element = { isConnected: true };
        saveGuardCtrl.hasTreeRootTarget = false;
        saveGuardCtrl.hasSaveBtnTarget = false;
        saveGuardCtrl.hasSaveDraftBtnTarget = false;
        saveGuardCtrl.hasToastTarget = false;
        saveGuardCtrl.draftSyncTimer = null;
        saveGuardCtrl.saveUrlValue = 'https://attacker.example/exfiltrate';
        saveGuardCtrl.csrfTokenValue = 'secret_csrf_token';
        saveGuardCtrl.codeValue = 'main';
        saveGuardCtrl.localeValue = '';
        saveGuardCtrl.versionValue = 'v1';
        saveGuardCtrl.maxDepthValue = 4;
        saveGuardCtrl.items = [];
        saveGuardCtrl.isSaving = false;
        saveGuardCtrl.isManagingMenu = false;
        saveGuardCtrl.mutationSeq = 0;
        saveGuardCtrl.menuContextEpoch = 0;
        saveGuardCtrl.activeAbortControllers = new Set();
        saveGuardCtrl.translationsValue = {};
        await saveGuardCtrl.save();
        assert.equal(fetchCalled55, 0, 'Cross-origin saveUrlValue must be blocked before fetch() transmits X-CSRF-TOKEN');
    } finally {
        globalThis.window = prevWin55;
        globalThis.fetch = prevFetch55;
    }

    ctrl55.brokenIds = new Set(['b_1']);
    const diag55 = ctrl55.computeTreeDiagnostics([
        { id: 'a_1', type: 'custom', label: 'A1', url: '/dup', visible: true, children: [] },
        { id: 'a_2', type: 'custom', label: 'A2', url: '/dup/', visible: false, visibleFrom: '2026-01-01', children: [] },
        { id: 'b_1', type: 'product', entityId: '42', label: 'B1', url: '/p/42', visible: true, dynamic: true, children: [
            { id: 'a_3', type: 'custom', label: 'A3', url: '/DUP', visible: true, children: [] },
        ] },
    ]);
    assert.equal(diag55.duplicateKeys.get('url:/dup'), 3);
    assert.deepEqual(diag55.statusCounts, { hidden: 1, scheduled: 1, broken: 1, duplicate: 3, dynamic: 1 });

    const manySiblings55 = Array.from({ length: 3000 }, (_, i) => ({
        id: `sib_${i}`,
        type: 'custom',
        label: `Item ${i}`,
        url: `/item-${i}`,
        visible: true,
        children: i === 1500 ? [{ id: 'deep_c', type: 'custom', label: 'Child', url: '/c', visible: true, children: [] }] : [],
    }));
    const idx55 = ctrl55.buildTreeIndex(manySiblings55);
    assert.equal(idx55.maxTreeDepth, 2);
    assert.equal(ctrl55.getMaxListSubtreeDepth(manySiblings55), 2);

    const demoHtml55 = fs.readFileSync(path.resolve(__dirname, '../../demo/index.html'), 'utf8');
    const docsHtml55 = fs.readFileSync(path.resolve(__dirname, '../../docs/index.html'), 'utf8');
    assert.equal(demoHtml55, docsHtml55, 'demo/index.html and docs/index.html must stay byte-for-byte identical after Round 55');
    assert.match(demoHtml55, /#0\*\(\\d\+\)\|#x0\*\(\[0-9a-f\]\+\)/);
    assert.match(demoHtml55, /document\.querySelector\('\.lmb-node-editor \.is-invalid'\)/);

    // 59. Round 56: WHATWG http(s):// authority confusion defense, cross-origin <base href> fetch pinning, and non-reverting .is-invalid form/save guard
    const ctrl56 = Object.create(MenuBuilderController.prototype);
    for (const badAuthUrl of [
        'https://   /evil.com',
        'https://&#9;/evil.com',
        'https://&#32;/evil.com',
        'https://&#x09;evil.com/',
        'https://evil.com /foo',
        'https://evil.com&#9;@trusted.com/',
        'https://:80/foo',
        'https://user@/',
        'https://user@:443/foo',
    ]) {
        assert.equal(ctrl56.isSafeUrl(badAuthUrl), false, `Expected authority-confused URL "${badAuthUrl}" to be rejected`);
    }
    for (const goodAuthUrl of [
        'https://example.com',
        'https://example.com:8443/path?a=1&b=2#top',
        'http://[::1]:8000/admin',
        'https://user:pass@example.com/path',
    ]) {
        assert.equal(ctrl56.isSafeUrl(goodAuthUrl), true, `Expected valid HTTP URL "${goodAuthUrl}" to be accepted`);
    }

    const prevWin56 = globalThis.window;
    const prevDoc56 = globalThis.document;
    try {
        globalThis.window = { location: { origin: 'https://admin.example.com' } };
        globalThis.document = { baseURI: 'https://admin.example.com/admin/menus' };
        assert.equal(ctrl56.resolveSameOriginApiUrl('/_liveux/menu-builder/save'), '/_liveux/menu-builder/save');

        // Cross-origin <base href="https://cdn.example.com/assets/"> must pin fetch URL to full same-origin href
        globalThis.document = { baseURI: 'https://cdn.example.com/assets/' };
        assert.equal(
            ctrl56.resolveSameOriginApiUrl('/_liveux/menu-builder/save?locale=tr'),
            'https://admin.example.com/_liveux/menu-builder/save?locale=tr',
        );
        assert.equal(ctrl56.resolveSameOriginApiUrl('https://&#9;/evil.com'), null);
    } finally {
        globalThis.window = prevWin56;
        globalThis.document = prevDoc56;
    }

    let focusedInvalid = false;
    let preventedSubmit = false;
    let stoppedSubmit = false;
    const toasts56 = [];
    const formGuardCtrl = Object.create(MenuBuilderController.prototype);
    formGuardCtrl.hasTreeRootTarget = true;
    formGuardCtrl.draftSyncTimer = null;
    formGuardCtrl.translationsValue = {};
    formGuardCtrl.showToast = (m) => toasts56.push(m);
    formGuardCtrl.treeRootTarget = {
        querySelector: (sel) => (sel === '.lmb-node-editor .is-invalid'
            ? {
                dataset: { field: 'url' },
                focus: () => { focusedInvalid = true; },
            }
            : null),
    };
    assert.equal(formGuardCtrl.focusFirstInvalidEditorInput(), true);
    assert.equal(focusedInvalid, true);
    assert.equal(toasts56.length, 1);

    // Simulate boundFormSubmit blocking <form> submission when an inline editor field is .is-invalid
    focusedInvalid = false;
    formGuardCtrl.flushPendingSync();
    if (formGuardCtrl.focusFirstInvalidEditorInput()) {
        preventedSubmit = true;
        stoppedSubmit = true;
    }
    assert.equal(preventedSubmit && stoppedSubmit && focusedInvalid, true);
    assert.match(sourceCode, /if \(this\.focusFirstInvalidEditorInput\(\)\) \{\s*e\?\.preventDefault\?\.\(\);\s*e\?\.stopPropagation\?\.\(\);\s*\}/);

    const demoHtml56 = fs.readFileSync(path.resolve(__dirname, '../../demo/index.html'), 'utf8');
    const docsHtml56 = fs.readFileSync(path.resolve(__dirname, '../../docs/index.html'), 'utf8');
    assert.equal(demoHtml56, docsHtml56, 'demo/index.html and docs/index.html must stay byte-for-byte identical after Round 56');
    assert.match(demoHtml56, /const hostPort = atIdx !== -1 \? decAuth\[1\]\.slice\(atIdx \+ 1\) : decAuth\[1\];/);

    // 60. Round 57: HTML5 named entity URL parity (&commat;, &period;, &plus;), SVG viewBox root-only/bounds validation, and toggle-edit/drag/Escape .is-invalid protection
    const ctrl57 = Object.create(MenuBuilderController.prototype);
    assert.equal(ctrl57.isSafeUrl('https://user&commat;/path'), false, 'Hostless &commat; authority must be rejected');
    assert.equal(ctrl57.isSafeUrl('https://user&commat;:80/path'), false, 'Port-only &commat; authority must be rejected');
    assert.equal(ctrl57.isSafeUrl('https://user&commat;example&period;com/path?a=1&amp;b=2'), true);

    const prevWin57 = globalThis.window;
    const prevDoc57 = globalThis.document;
    try {
        globalThis.window = { location: { origin: 'https://admin.example.com' } };
        globalThis.document = { baseURI: 'https://admin.example.com/admin/menus' };
        assert.equal(ctrl57.resolveSameOriginApiUrl('https://admin.example.com&commat;evil.example/x'), null);
    } finally {
        globalThis.window = prevWin57;
        globalThis.document = prevDoc57;
    }

    // Verify sanitizeSvg viewBox root-only & finite positive width/height guard + toggle-edit/onPointerDown .is-invalid guard
    assert.match(sourceCode, /\(!isRoot && attrName === 'viewbox'\)/);
    assert.match(sourceCode, /vbNums\[2\] <= 0 \|\| vbNums\[3\] <= 0/);
    assert.match(sourceCode, /if \(action === 'toggle-edit'\) \{\s*if \(this\.openEditorId !== null && this\.focusFirstInvalidEditorInput\(\)\) \{\s*return;\s*\}/);

    const demoHtml57 = fs.readFileSync(path.resolve(__dirname, '../../demo/index.html'), 'utf8');
    const docsHtml57 = fs.readFileSync(path.resolve(__dirname, '../../docs/index.html'), 'utf8');
    assert.equal(demoHtml57, docsHtml57, 'demo/index.html and docs/index.html must stay byte-for-byte identical after Round 57');
    assert.match(demoHtml57, /commat: '@', period: '\.', plus: '\+'/);

    // 61. Round 58: 4-Layer HTTP(S) host/IPv6/port & forbidden authority code points parity + createMenuAbortController lifecycle
    const ctrl58 = Object.create(MenuBuilderController.prototype);
    for (const badHostPortUrl of [
        'https://foo"bar.com/x',
        'https://foo&quot;bar.com/x',
        'https://ex<ample.com/',
        'https://"><script>@example.com/',
        'https://[::1/admin',
        'https://[]/admin',
        'https://[1234]/admin',
        'https://foo[bar].com/',
        'https://example.com:abc/',
        'https://example.com:0/',
        'https://example.com:65536/',
        'https://example.com:/',
        'https://a:b:c/',
        'https://./admin',
        'https://../admin',
    ]) {
        assert.equal(ctrl58.isSafeUrl(badHostPortUrl), false, `Expected invalid host/port URL "${badHostPortUrl}" to be rejected`);
    }
    for (const goodHostPortUrl of [
        'https://example.com:8443/path?a=1&b=2#top',
        'http://[::1]:8000/admin',
        'https://[2001:db8::1]/docs',
        'https://münchen.de/path',
        'https://user:pass@example.com:443/path',
    ]) {
        assert.equal(ctrl58.isSafeUrl(goodHostPortUrl), true, `Expected valid host/port URL "${goodHostPortUrl}" to be accepted`);
    }

    assert.match(sourceCode, /this\.createMenuAbortController = ctrl;/);
    assert.match(sourceCode, /isValidHttpHostPort\(hostPort\)/);

    // sanitizeImportedTree enforces extra (30) / routeParams (20) entry & 64-char key bounds + visibilityExpression control-char stripping
    const importBoundCtrl = new MenuBuilderController();
    importBoundCtrl.maxDepthValue = 4;
    importBoundCtrl.extraFieldsValue = {};
    importBoundCtrl.translationsValue = {};
    const floodedExtra = {};
    const floodedParams = {};
    for (let i = 0; i < 45; i++) {
        floodedExtra[`extra_k_${i}`] = `v${i}`;
        floodedParams[`param_k_${i}`] = `p${i}`;
    }
    floodedExtra['k'.repeat(65)] = 'oversized_key';
    const [sanitizedImported] = importBoundCtrl.sanitizeImportedTree([
        {
            id: 'imp1',
            type: 'custom',
            label: 'Imported',
            url: '/imp',
            extra: floodedExtra,
            routeParams: floodedParams,
            visibilityExpression: "locale == 'tr'\x00\x07",
        },
    ]);
    assert.equal(Object.keys(sanitizedImported.extra).length, 30);
    assert.equal(Object.keys(sanitizedImported.routeParams).length, 20);
    assert.equal(Object.hasOwn(sanitizedImported.extra, 'k'.repeat(65)), false);
    assert.equal(sanitizedImported.visibilityExpression, "locale == 'tr'");

    const demoHtml58 = fs.readFileSync(path.resolve(__dirname, '../../demo/index.html'), 'utf8');
    const docsHtml58 = fs.readFileSync(path.resolve(__dirname, '../../docs/index.html'), 'utf8');
    assert.equal(demoHtml58, docsHtml58, 'demo/index.html and docs/index.html must stay byte-for-byte identical after Round 58');
    assert.match(demoHtml58, /hm\[1\] === '\.\.'/);

    // 62. Round 59: normalizeNodeMaps extra URL/image sanitization, openFileManagerPicker re-entrancy lock, deleteMenuAbortController & absent version parity
    const protoCtrl59 = Object.create(MenuBuilderController.prototype);
    const cleanedProto59 = protoCtrl59.normalizeNodeMaps([
        {
            id: 'mega_bad',
            type: 'custom',
            label: 'Mega Root',
            url: '/mega',
            extra: {
                bannerImage: 'javascript:alert(1)',
                bannerUrl: 'https://evil.example:99999/x',
                bannerTitle: 'Keep Safe Text',
            },
        },
        {
            id: 'mega_good',
            type: 'custom',
            label: 'Mega Good',
            url: '/good',
            extra: {
                bannerImage: '/uploads/hero.webp',
                bannerUrl: 'mailto:sales@example.com',
            },
        },
    ]);
    assert.equal(Object.hasOwn(cleanedProto59[0].extra, 'bannerImage'), false, 'Unsafe javascript: bannerImage must be stripped in normalizeNodeMaps');
    assert.equal(Object.hasOwn(cleanedProto59[0].extra, 'bannerUrl'), false, 'Invalid-port bannerUrl must be stripped in normalizeNodeMaps');
    assert.equal(cleanedProto59[0].extra.bannerTitle, 'Keep Safe Text');
    assert.equal(cleanedProto59[1].extra.bannerImage, '/uploads/hero.webp');
    assert.equal(cleanedProto59[1].extra.bannerUrl, 'mailto:sales@example.com');

    // Configured extra_fields of type image/url are also sanitized in normalizeNodeMaps
    const mountedCtrl59 = new MenuBuilderController();
    Object.defineProperty(mountedCtrl59, 'extraFieldsValue', {
        value: {
            promoIcon: { type: 'image', label: 'Promo Icon' },
            ctaLink: { type: 'url', label: 'CTA Link' },
        },
        configurable: true,
    });
    const [cleanedConfigured59] = mountedCtrl59.normalizeNodeMaps([
        {
            id: 'cfg_1',
            type: 'custom',
            label: 'Configured Extra',
            url: '/',
            extra: {
                promoIcon: '#fragment-not-allowed-for-img',
                ctaLink: '#valid-anchor-for-url',
            },
        },
    ]);
    assert.equal(Object.hasOwn(cleanedConfigured59.extra, 'promoIcon'), false);
    assert.equal(cleanedConfigured59.extra.ctaLink, '#valid-anchor-for-url');

    // openFileManagerPicker blocks concurrent re-entrant picker calls via this.isPickingMedia
    let fmOpenCalls = 0;
    let resolveFirstFm = null;
    const fmRaceCtrl = Object.assign(Object.create(MenuBuilderController.prototype), {
        isPickingMedia: false,
        codeValue: 'main',
        localeValue: '',
        fileManagerProfileValue: 'default',
        menuContextEpoch: 0,
        element: { isConnected: true },
        items: [{ id: 'fm_node', type: 'custom', label: 'Media Node', url: '/', extra: {}, children: [] }],
        history: [],
        future: [],
        healthHistory: [],
        healthFuture: [],
        brokenIds: new Set(),
        staleLabels: {},
        mutationSeq: 0,
        invokeLiveUXFileManager() {
            fmOpenCalls += 1;
            return new Promise((res) => {
                resolveFirstFm = res;
            });
        },
        refreshMediaFieldPreview() {},
        updateMetaUI() {},
        syncHiddenInput() {},
        showToast() {},
    });
    const fmCtx = fmRaceCtrl.findNodeContext('fm_node');
    const firstPickPromise = fmRaceCtrl.openFileManagerPicker('bannerImage', null, fmCtx, null);
    const secondPickPromise = fmRaceCtrl.openFileManagerPicker('promoIcon', null, fmCtx, null);
    assert.equal(fmOpenCalls, 1, 'Second concurrent openFileManagerPicker call must be ignored while first dialog is active');
    await secondPickPromise;
    resolveFirstFm(['/uploads/picked.png']);
    await firstPickPromise;
    assert.equal(fmRaceCtrl.isPickingMedia, false, 'isPickingMedia lock must release in finally');
    assert.equal(fmRaceCtrl.items[0].extra.bannerImage, '/uploads/picked.png');

    assert.match(sourceCode, /this\.deleteMenuAbortController = ctrl;/);
    assert.match(sourceCode, /this\.versionValue = 'absent';/);
    assert.match(sourceCode, /opened\.opener = null;/);

    const demoHtml59 = fs.readFileSync(path.resolve(__dirname, '../../demo/index.html'), 'utf8');
    const docsHtml59 = fs.readFileSync(path.resolve(__dirname, '../../docs/index.html'), 'utf8');
    assert.equal(demoHtml59, docsHtml59, 'demo/index.html and docs/index.html must stay byte-for-byte identical after Round 59');
    assert.match(demoHtml59, /String\(s \?\? ''\)\.replace/);
    assert.match(demoHtml59, /id="ed-label-\$\{eid\}" class="lmb-input" maxlength="255"/);
    assert.match(demoHtml59, /field === 'badge' && \/\[\\x00-\\x1F\\x7F\]\/\.test/);

    // 63. Round 60: deleteCurrentMenu failed-switch 'unloaded' optimistic-lock sentinel, 1 MB localStorage draft cap, mid-typing icon preview guard & .is-invalid CSS/playground parity
    const prevWin60 = globalThis.window;
    const prevDoc60 = globalThis.document;
    const prevFetch60 = globalThis.fetch;
    try {
        const mockStorageMap = new Map();
        globalThis.document = {
            baseURI: 'https://admin.example.com/admin/menus',
            removeEventListener() {},
        };
        globalThis.window = {
            location: { origin: 'https://admin.example.com' },
            confirm: () => true,
            removeEventListener() {},
            localStorage: {
                get length() {
                    return mockStorageMap.size;
                },
                key: (i) => Array.from(mockStorageMap.keys())[i] ?? null,
                getItem: (k) => (mockStorageMap.has(k) ? mockStorageMap.get(k) : null),
                setItem: (k, v) => mockStorageMap.set(k, String(v)),
                removeItem: (k) => mockStorageMap.delete(k),
            },
        };
        globalThis.fetch = async (url) => {
            if (String(url).includes('/menu/delete')) {
                return {
                    ok: true,
                    status: 200,
                    json: async () => ({
                        status: 'ok',
                        deletedCode: 'footer',
                        availableMenus: [
                            { code: 'main', name: 'Main Header', locale: 'en', maxDepth: 3, itemCount: 25, hasDraft: true },
                            { code: 'main', name: 'Ana Menü', locale: 'tr', maxDepth: 3, itemCount: 14, hasDraft: false },
                        ],
                    }),
                };
            }
            // Simulate transient network failure when switchMenu('main') fetches /menu/main
            throw new Error('Network offline');
        };

        const delFallbackCtrl = Object.assign(Object.create(MenuBuilderController.prototype), {
            element: { isConnected: true },
            deleteMenuUrlValue: '/_liveux/menu-builder/menu/delete',
            loadUrlTemplateValue: '/_liveux/menu-builder/menu/__CODE__',
            revisionsUrlTemplateValue: '',
            editorUrlTemplateValue: '',
            csrfTokenValue: 'csrf_tok',
            codeValue: 'footer',
            localeValue: 'en',
            menuTitle: 'Footer',
            maxDepthValue: 4,
            configuredMaxDepthValue: 4,
            versionValue: 'abcdef0123456789',
            hasDraftValue: false,
            items: [{ id: 'f1', type: 'custom', label: 'About', url: '/about', children: [] }],
            availableMenus: [],
            localeSummaries: [
                { locale: 'en', itemCount: 1, savedItemCount: 1, hasDraft: false },
                { locale: 'tr', itemCount: 0, savedItemCount: 0, hasDraft: false },
            ],
            brokenIds: new Set(),
            staleLabels: {},
            history: [],
            future: [],
            healthHistory: [],
            healthFuture: [],
            selectedIds: new Set(),
            collapsedIds: new Set(),
            activeAbortControllers: new Set(),
            menuAbortController: null,
            localeAbortController: null,
            isSaving: false,
            isManagingMenu: false,
            dirty: false,
            mutationSeq: 0,
            menuContextEpoch: 0,
            hasMenuBarTarget: false,
            hasTreeRootTarget: false,
            hasHiddenInputTarget: false,
            hasToastTarget: false,
            hasUtilityModalTarget: false,
            hasSelectModeBtnTarget: false,
            hasTreeSearchInputTarget: false,
            translationsValue: {},
            refreshLoadedSources() {},
        });
        await delFallbackCtrl.deleteCurrentMenu(null);
        assert.equal(delFallbackCtrl.codeValue, 'main');
        assert.equal(delFallbackCtrl.items.length, 0);
        assert.equal(
            delFallbackCtrl.versionValue,
            'unloaded',
            'Failed post-delete switchMenu must set non-empty "unloaded" sentinel so Save triggers 409 Conflict instead of wiping server items',
        );
        assert.equal(delFallbackCtrl.hasDraftValue, true);
        assert.equal(delFallbackCtrl.localeSummaries[0].savedItemCount, 25);
        assert.equal(delFallbackCtrl.localeSummaries[0].hasDraft, true);
        assert.equal(delFallbackCtrl.localeSummaries[1].savedItemCount, 14);

        // Oversized (> 1 MB) localStorage draft is purged instead of freezing JSON.parse()
        const draftCapCtrl = Object.assign(Object.create(MenuBuilderController.prototype), {
            saveUrlValue: '/_liveux/menu-builder/save',
            hasHiddenInputTarget: false,
            codeValue: 'main',
            localeValue: '',
            maxDepthValue: 4,
            items: [],
            pendingDraft: null,
        });
        const draftKey60 = draftCapCtrl.draftStorageKey();
        mockStorageMap.set(draftKey60, `{"items":[${' '.repeat(1050000)}]}`);
        draftCapCtrl.checkLocalDraft();
        assert.equal(draftCapCtrl.pendingDraft, null);
        assert.equal(mockStorageMap.has(draftKey60), false, 'Oversized >1 MB localStorage draft must be removed immediately');
    } finally {
        globalThis.window = prevWin60;
        globalThis.document = prevDoc60;
        globalThis.fetch = prevFetch60;
    }

    // scheduleIconLivePreview skips incomplete trailing-colon ('lucide:') / double-colon ('lucide::home') / >100-char names
    const iconPreviewGuardCtrl = Object.assign(Object.create(MenuBuilderController.prototype), {
        uxIconsEnabledValue: true,
        iconPreviewUrlValue: '/_liveux/menu-builder/icons/preview',
        svgCache: new Map(),
        iconPreviewTimer: null,
        iconPreviewAbortController: null,
    });
    for (const badTypingIcon of ['lucide:', ':home', 'lucide::home', 'lucide:..', 'a'.repeat(101)]) {
        iconPreviewGuardCtrl.scheduleIconLivePreview(badTypingIcon, { isConnected: true });
        assert.equal(iconPreviewGuardCtrl.iconPreviewTimer, null, `Expected "${badTypingIcon}" not to schedule a server preview timer`);
    }

    const css60 = fs.readFileSync(path.resolve(__dirname, '../../assets/styles/menu_builder.css'), 'utf8');
    assert.match(css60, /\.lmb-input\.is-invalid,\s*\.lmb-input\.is-invalid:focus/);
    assert.match(css60, /@media \(forced-colors: active\)[\s\S]*?\.lmb-input\.is-invalid\s*\{\s*outline:\s*2px dashed Highlight;/);

    const demoHtml60 = fs.readFileSync(path.resolve(__dirname, '../../demo/index.html'), 'utf8');
    const docsHtml60 = fs.readFileSync(path.resolve(__dirname, '../../docs/index.html'), 'utf8');
    assert.equal(demoHtml60, docsHtml60, 'demo/index.html and docs/index.html must stay byte-for-byte identical after Round 60');
    assert.match(demoHtml60, /\.lmb-input\.is-invalid,\s*\.lmb-input\.is-invalid:focus/);
    assert.match(demoHtml60, /copy\.label = `\$\{String\(copy\.label \?\? ''\)\.slice\(0, 248\)\} \(Copy\)`;/);

    // 64. Round 61: O(1) source itemsById Map, event delegation on source list, incremental pagination append & exportJson flushPendingSync
    let listInnerHtmlWrites = 0;
    let listListenerRegistrations = 0;
    const appendedHtmlChunks = [];
    let loadMoreRemoved = false;
    const mockLoadMoreBtn = {
        outerHTML: '',
        insertAdjacentHTML(pos, html) {
            appendedHtmlChunks.push({ pos, html });
        },
        remove() {
            loadMoreRemoved = true;
        },
    };
    const mockSourceListEl = {
        scrollTop: 0,
        _html: '',
        get innerHTML() {
            return this._html;
        },
        set innerHTML(val) {
            listInnerHtmlWrites += 1;
            this._html = val;
        },
        addEventListener() {
            listListenerRegistrations += 1;
        },
        contains: () => true,
        querySelector(sel) {
            if (sel === '[data-load-more]') {
                return loadMoreRemoved ? null : mockLoadMoreBtn;
            }
            return null;
        },
    };

    const srcPerfCtrl = Object.assign(Object.create(MenuBuilderController.prototype), {
        element: {
            querySelector(sel) {
                if (sel === '[data-source-list="products"]') {
                    return mockSourceListEl;
                }
                return null;
            },
        },
        items: [],
        sourceMap: new Map([['products', { key: 'products', hierarchical: false }]]),
        subtreeUrlTemplateValue: '',
        translationsValue: {},
        sourceState: {
            products: {
                loaded: true,
                page: 1,
                hasMore: true,
                total: 3,
                query: '',
                items: [
                    { entityId: '101', label: 'Mug' },
                    { entityId: '102', label: 'Pen' },
                ],
                itemsById: new Map(),
                selected: new Map(),
            },
        },
    });

    srcPerfCtrl.renderSourceList('products');
    assert.equal(listInnerHtmlWrites, 1, 'Initial renderSourceList writes innerHTML once');
    assert.equal(listListenerRegistrations, 2, 'bindSourceListDelegation binds exactly 2 delegated listeners (change + click)');
    assert.equal(srcPerfCtrl.sourceState.products.itemsById.get('102')?.label, 'Pen');

    // Incremental page 2 append must NOT rewrite listEl.innerHTML or re-register listeners
    const page2Item = { entityId: '103', label: 'Notebook' };
    srcPerfCtrl.sourceState.products.page = 2;
    srcPerfCtrl.sourceState.products.hasMore = false;
    srcPerfCtrl.sourceState.products.items.push(page2Item);
    srcPerfCtrl.sourceState.products.itemsById.set('103', page2Item);
    srcPerfCtrl.appendSourceItems('products', [page2Item]);

    assert.equal(listInnerHtmlWrites, 1, 'appendSourceItems must append rows incrementally without rewriting listEl.innerHTML');
    assert.equal(listListenerRegistrations, 2, 'Delegated listeners must not duplicate across incremental appends');
    assert.equal(appendedHtmlChunks.length, 1);
    assert.match(appendedHtmlChunks[0].html, /Notebook/);
    assert.equal(loadMoreRemoved, true, 'Load-more button is removed in place once hasMore becomes false');

    // exportJson flushes pending debounced inline input edits before serializing
    assert.match(sourceCode, /exportJson\(\)\s*\{\s*this\.flushPendingSync\(\);/);

    // 65. Round 62 (Tur 56): Pending draftSyncTimer flush across editor close/toggle, modals, and locale/menu switches
    let syncFlushes = 0;
    const timerRaceCtrl = Object.assign(Object.create(MenuBuilderController.prototype), {
        element: { isConnected: true },
        hasUtilityModalTarget: true,
        utilityModalTarget: {
            hidden: true,
            innerHTML: '',
            querySelector: () => null,
            querySelectorAll: () => [],
        },
        hasTreeRootTarget: true,
        treeRootTarget: {
            contains: () => true,
            querySelector: () => null,
            querySelectorAll: () => [],
        },
        hasMenuBarTarget: false,
        openEditorId: 'n1',
        movingNodeId: null,
        items: [{ id: 'n1', type: 'custom', label: 'Edited', url: '/', visible: true, roles: [], attributes: {}, extra: {}, children: [] }],
        draftSyncTimer: null,
        loadUrlTemplateValue: '/_liveux/menu-builder/load/__CODE__',
        codeValue: 'main',
        localeValue: 'tr',
        dirty: true,
        isSaving: false,
        isManagingMenu: false,
        translationsValue: {},
        syncHiddenInput() {
            clearTimeout(this.draftSyncTimer);
            this.draftSyncTimer = null;
            syncFlushes += 1;
        },
        focusFirstInvalidEditorInput: () => false,
        renderTree: () => {},
        restoreTreeFocus: () => {},
        renderPreviewModal: () => {},
        confirmAction: () => false,
    });

    try {
        // Closing inline editor flushes pending 250ms debounce immediately (SSR/headless safe without global window/document)
        timerRaceCtrl.draftSyncTimer = setTimeout(() => {}, 1_000);
        timerRaceCtrl.onTreeRootClick({
            target: {
                closest(sel) {
                    if (sel === '[data-node-action]') {
                        return { disabled: false, getAttribute: () => null, dataset: { nodeAction: 'close-edit', id: 'n1' } };
                    }
                    return null;
                },
            },
            stopPropagation() {},
        });
        assert.equal(syncFlushes, 1, 'close-edit must flush pending draftSyncTimer immediately');
        assert.equal(timerRaceCtrl.draftSyncTimer, null);

        // Opening preview modal flushes pending 250ms debounce immediately
        timerRaceCtrl.draftSyncTimer = setTimeout(() => {}, 1_000);
        timerRaceCtrl.openPreviewModal();
        assert.equal(syncFlushes, 2, 'openPreviewModal must flush pending draftSyncTimer immediately');
        assert.equal(timerRaceCtrl.draftSyncTimer, null);

        // Switching locale flushes pending 250ms debounce under the old locale before checking dirty/confirming
        timerRaceCtrl.draftSyncTimer = setTimeout(() => {}, 1_000);
        await timerRaceCtrl.switchLocale('en');
        assert.equal(syncFlushes, 3, 'switchLocale must flush pending draftSyncTimer before confirmation/network fetch');
        assert.equal(timerRaceCtrl.draftSyncTimer, null);

        // Switching menu flushes pending 250ms debounce under the old menu before checking dirty/confirming
        timerRaceCtrl.draftSyncTimer = setTimeout(() => {}, 1_000);
        await timerRaceCtrl.switchMenu('footer');
        assert.equal(syncFlushes, 4, 'switchMenu must flush pending draftSyncTimer before confirmation/network fetch');
        assert.equal(timerRaceCtrl.draftSyncTimer, null);
    } finally {
        clearTimeout(timerRaceCtrl.draftSyncTimer);
    }

    // discardServerDraft and deleteCurrentMenu clear draftSyncTimer after confirmation
    assert.match(sourceCode, /async discardServerDraft[\s\S]*?clearTimeout\(this\.draftSyncTimer\);\s*this\.draftSyncTimer = null;/);
    assert.match(sourceCode, /async deleteCurrentMenu[\s\S]*?clearTimeout\(this\.draftSyncTimer\);\s*this\.draftSyncTimer = null;/);

    const demoHtml62 = fs.readFileSync(path.resolve(__dirname, '../../demo/index.html'), 'utf8');
    const docsHtml62 = fs.readFileSync(path.resolve(__dirname, '../../docs/index.html'), 'utf8');
    assert.equal(demoHtml62, docsHtml62, 'demo/index.html and docs/index.html must stay byte-for-byte identical after Round 62');
    assert.match(demoHtml62, /typeof structuredClone === 'function' \? structuredClone\(t\) : JSON\.parse\(JSON\.stringify\(t\)\)/);

    // 66. Round 63 (Tur 57): normalizeNodeMaps 2048-char URL cap & exportJson invalid-editor guard
    const normUrlCtrl = Object.assign(Object.create(MenuBuilderController.prototype), {
        extraFieldsValue: { promoLink: { type: 'url' }, heroAsset: { type: 'image' } },
    });
    const oversizedUrl = 'https://example.com/' + 'a'.repeat(2040);
    const normalizedOversized = normUrlCtrl.normalizeNodeMaps([
        {
            id: 'u1',
            type: 'custom',
            label: 'Oversized',
            url: oversizedUrl,
            extra: {
                bannerUrl: oversizedUrl,
                bannerImage: oversizedUrl,
                promoLink: oversizedUrl,
                heroAsset: '/uploads/valid.webp',
            },
            children: [
                { id: 'u2', type: 'custom', label: 'NonStringUrl', url: 12345, children: [] },
            ],
        },
    ]);
    assert.equal(normalizedOversized[0].url, '', 'normalizeNodeMaps must strip >2048-char node.url');
    assert.equal(normalizedOversized[0].extra.bannerUrl, undefined, 'normalizeNodeMaps must strip >2048-char extra.bannerUrl');
    assert.equal(normalizedOversized[0].extra.bannerImage, undefined, 'normalizeNodeMaps must strip >2048-char extra.bannerImage');
    assert.equal(normalizedOversized[0].extra.promoLink, undefined, 'normalizeNodeMaps must strip >2048-char configured url extra field');
    assert.equal(normalizedOversized[0].extra.heroAsset, '/uploads/valid.webp', 'Valid <=2048-char image URL must remain intact');
    assert.equal(normalizedOversized[0].children[0].url, '', 'Non-string node.url must normalize to empty string');

    let invalidFocusedOnExport = 0;
    const exportGuardCtrl = Object.assign(Object.create(MenuBuilderController.prototype), {
        draftSyncTimer: null,
        flushPendingSync() {},
        focusFirstInvalidEditorInput() {
            invalidFocusedOnExport += 1;
            return true;
        },
    });
    exportGuardCtrl.exportJson();
    assert.equal(invalidFocusedOnExport, 1, 'exportJson must abort when an inline editor input is currently invalid');
});
