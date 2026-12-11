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
    assert.match(cssCode, /\.lmb-node-card\.is-hidden-item\s*>\s*\.lmb-node-row/);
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
    assert.match(demoHtml, /\.lmb-node-card\.is-hidden-item\s*>\s*\.lmb-node-row/);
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
    assert.equal(ctrl.getContrastTextColor('#facc15'), '#111827');
    assert.equal(ctrl.getContrastTextColor('#ffffff'), '#111827');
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
        ctrl.undo = () => { undoCalled = true; };
        let saveCalled = false;
        ctrl.save = () => { saveCalled = true; };
        let preventedCtrlS = false;

        ctrl.onKeyDown({ key: '/', ctrlKey: false, metaKey: false, altKey: false, preventDefault: () => {} });
        ctrl.onKeyDown({ key: 'z', ctrlKey: true, metaKey: false, altKey: false, shiftKey: false, preventDefault: () => {} });
        ctrl.onKeyDown({ key: 's', ctrlKey: true, metaKey: false, altKey: false, preventDefault: () => { preventedCtrlS = true; } });

        assert.equal(focusCalled, false);
        assert.equal(undoCalled, false);
        assert.equal(saveCalled, false);
        assert.equal(preventedCtrlS, true);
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
    assert.match(demoHtml, /\^https\?:\\\/\\\/\[\^\\\\\]/);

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
});
