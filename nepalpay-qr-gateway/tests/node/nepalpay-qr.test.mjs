import test from 'node:test';
import assert from 'node:assert/strict';
import fs from 'node:fs';
import path from 'node:path';
import { createRequire } from 'node:module';
import { fileURLToPath } from 'node:url';

const require = createRequire(import.meta.url);
const __dirname = path.dirname(fileURLToPath(import.meta.url));
const checkout = require('../../assets/js/nepalpay-qr-checkout.js');
const qrEncoder = require('../../assets/js/nepalpay-qr-encoder.js');

test('Frontend checkout JS never opens browser WebSockets or holds WS credentials', () => {
    const src = fs.readFileSync(path.resolve(__dirname, '../../assets/js/nepalpay-qr-checkout.js'), 'utf8');
    assert.equal(src.includes('new WebSocket'), false, 'Browser must never open direct WebSocket to NCHL');
    assert.equal(src.includes('ws_session'), false, 'Browser must never reference ws_session');
    assert.equal(src.includes('api_token'), false, 'Browser must never reference api_token');
    assert.equal(src.includes('currentTx.status = resData.status'), true, 'handleVerifiedState must sync currentTx.status');
});

test('WsTxnRecord classifier rejects ENTR/PARSED as unpaid and accepts only COMPLETED + debit_status 000', () => {
    assert.deepEqual(checkout.classifyWsTxnRecord({ status: 'ENTR' }).isPaid, false);
    assert.equal(checkout.classifyWsTxnRecord({ status: 'ENTR' }).phase, 'entr');

    assert.equal(checkout.classifyWsTxnRecord({ status: 'PARSED' }).isPaid, false);
    assert.equal(checkout.classifyWsTxnRecord({ status: 'PARSED' }).phase, 'parsed');

    assert.equal(checkout.classifyWsTxnRecord({ status: 'FAILED', debit_status: '1000' }).isPaid, false);
    assert.equal(checkout.classifyWsTxnRecord({ status: 'FAILED', debit_status: '1000' }).phase, 'failed');

    // COMPLETED without debit_status 000 must NOT mark paid.
    assert.equal(checkout.classifyWsTxnRecord({ status: 'COMPLETED', debit_status: '999' }).isPaid, false);

    // COMPLETED with debit_status 000 marks paid.
    const ok = checkout.classifyWsTxnRecord({
        status: 'COMPLETED',
        debit_status: '000',
        credit_status: '000',
        txn_id: '2107280000000075KLO',
    });
    assert.equal(ok.isPaid, true);
    assert.equal(ok.phase, 'completed');
});

test('Countdown formatter renders mm:ss cleanly', () => {
    assert.equal(checkout.formatCountdown(180), '03:00');
    assert.equal(checkout.formatCountdown(65), '01:05');
    assert.equal(checkout.formatCountdown(-5), '00:00');
});

test('QR encoder produces valid ISO 18004 structure, finder patterns, timing patterns, and SVG for EMVCo payload', () => {
    const sampleEmv = '00020101021226380016np.com.nepalpay.01140000250152045541530352454045.005802NP5912TESTMERCHANT6009Kathmandu62200306Store10709Terminal16304ABCD';
    const res = qrEncoder.encodeMatrix(sampleEmv);

    assert.ok(res.version >= 5 && res.version <= 16);
    assert.equal(res.size, res.version * 4 + 17);
    assert.equal(res.grid.length, res.size);

    // Verify top-left, top-right, bottom-left 7x7 finder outer borders and 3x3 center squares.
    const corners = [
        [0, 0],
        [0, res.size - 7],
        [res.size - 7, 0],
    ];
    for (const [top, left] of corners) {
        for (let i = 0; i < 7; i++) {
            assert.equal(res.grid[top][left + i], 1);
            assert.equal(res.grid[top + 6][left + i], 1);
            assert.equal(res.grid[top + i][left], 1);
            assert.equal(res.grid[top + i][left + 6], 1);
        }
        assert.equal(res.grid[top + 3][left + 3], 1);
        assert.equal(res.grid[top + 1][left + 1], 0);
    }

    // Verify dark module at (4*version + 9, 8) = (size - 8, 8).
    assert.equal(res.grid[res.size - 8][8], 1);

    // Verify timing strip alternates 1,0,1,0 on row 6 and col 6 between finders.
    for (let c = 8; c < res.size - 8; c++) {
        assert.equal(res.grid[6][c], c % 2 === 0 ? 1 : 0);
        assert.equal(res.grid[c][6], c % 2 === 0 ? 1 : 0);
    }

    const svg = qrEncoder.toSvg(sampleEmv);
    assert.ok(svg.startsWith('<svg xmlns="http://www.w3.org/2000/svg"'));
    assert.ok(svg.includes('<path d="'));
    assert.ok(svg.endsWith('</svg>'));
});

test('Frontend checkout JS hardens lifecycle, safe redirect URLs, and duplicate initiate protection', () => {
    const src = fs.readFileSync(path.resolve(__dirname, '../../assets/js/nepalpay-qr-checkout.js'), 'utf8');
    assert.equal(src.includes('document.readyState'), true, 'Supports deferred script execution after DOMContentLoaded');
    assert.equal(src.includes('isInitiating'), true, 'Guards against double-click initiate calls');
    assert.equal(checkout.isSafeRedirectUrl('https://merchant.com.np/checkout/order-received/12/?key=wc_order_1'), true);
    assert.equal(checkout.isSafeRedirectUrl('/checkout/order-received/12/'), true);
    assert.equal(checkout.isSafeRedirectUrl('javascript:alert(1)'), false);
    assert.equal(checkout.isSafeRedirectUrl('//evil.example.com'), false);
    assert.equal(checkout.isSafeQrDataUri('data:image/png;base64,iVBORw0KGgo='), true);
    assert.equal(checkout.isSafeQrDataUri('data:image/svg+xml;base64,PHN2Zz4='), false);
    assert.equal(checkout.isSafeQrDataUri('javascript:alert(1)'), false);
});

test('All PHP files enforce ABSPATH/CLI guards, PHP 7.4 syntax, and WooCommerce signature compatibility', () => {
    const rootDir = path.resolve(__dirname, '../..');
    function walkPhp(dir) {
        return fs.readdirSync(dir, { withFileTypes: true }).flatMap((entry) => {
            const full = path.join(dir, entry.name);
            return entry.isDirectory() ? walkPhp(full) : (entry.name.endsWith('.php') ? [full] : []);
        });
    }
    const phpFiles = walkPhp(rootDir);
    assert.equal(phpFiles.length, 16, 'Expected 16 PHP files in plugin');

    for (const file of phpFiles) {
        const src = fs.readFileSync(file, 'utf8');
        const rel = path.relative(rootDir, file);
        const isTestScript = rel === path.join('tests', 'php', 'NepalpayQrTest.php');
        const isUninstall = rel === 'uninstall.php';
        if (isTestScript) {
            assert.equal(src.includes('PHP_SAPI'), true, `${rel} must guard against HTTP web execution`);
        } else if (isUninstall) {
            assert.equal(src.includes('WP_UNINSTALL_PLUGIN'), true, 'uninstall.php must require WP_UNINSTALL_PLUGIN');
        } else {
            assert.equal(src.includes("defined('ABSPATH')"), true, `${rel} must require ABSPATH`);
        }
        assert.equal(src.includes('str_contains('), false, `${rel} must stay PHP 7.4 compatible (no str_contains)`);
        assert.equal(src.includes('str_starts_with('), false, `${rel} must stay PHP 7.4 compatible (no str_starts_with)`);
        assert.equal(src.includes('str_ends_with('), false, `${rel} must stay PHP 7.4 compatible (no str_ends_with)`);
        assert.equal(src.includes('?->'), false, `${rel} must stay PHP 7.4 compatible (no nullsafe ?->)`);
        assert.equal(/\bmatch\s*\(/.test(src), false, `${rel} must stay PHP 7.4 compatible (no PHP 8 match expression)`);
    }

    const wcGateway = fs.readFileSync(path.join(rootDir, 'includes/class-wc-gateway-nepalpay-qr.php'), 'utf8');
    const blocksSupport = fs.readFileSync(path.join(rootDir, 'includes/class-nepalpay-blocks-support.php'), 'utf8');
    const mainBootstrap = fs.readFileSync(path.join(rootDir, 'nepalpay-qr-gateway.php'), 'utf8');
    const restController = fs.readFileSync(path.join(rootDir, 'includes/class-nepalpay-rest-controller.php'), 'utf8');
    assert.equal(/function process_payment\(\$order_id\)\s*:/.test(wcGateway), false, 'WC_Payment_Gateway::process_payment must omit return type');
    assert.equal(/function is_available\(\)\s*:/.test(wcGateway), false, 'WC_Payment_Gateway::is_available must omit return type');
    assert.equal(/function is_active\(\)\s*:/.test(blocksSupport), false, 'AbstractPaymentMethodType::is_active must omit return type');
    assert.equal(mainBootstrap.indexOf('class-nepalpay-blocks-support.php') > mainBootstrap.indexOf('AbstractPaymentMethodType'), true, 'Blocks support file must load only after AbstractPaymentMethodType class check');
    assert.equal(restController.includes('scalar_param('), true, 'REST controller must sanitize scalar inputs cleanly');
});

test('QR Reed-Solomon encoder produces deterministic EC codewords with zero generator remainder', () => {
    const ec = qrEncoder.rsEncode(new Uint8Array([0x10, 0x20, 0x0c, 0x56]), 10);
    assert.equal(ec.length, 10);
    // Encoding [data || ec] again should yield all-zero remainder.
    const combined = new Uint8Array([0x10, 0x20, 0x0c, 0x56, ...ec]);
    const check = qrEncoder.rsEncode(combined, 10);
    assert.deepEqual(Array.from(check), new Array(10).fill(0));
});

test('Official NEPALPAY vector logo SVG is clean static markup without script or foreignObject', () => {
    const svgPath = path.resolve(__dirname, '../../assets/images/nepalpay-logo.svg');
    const svg = fs.readFileSync(svgPath, 'utf8');
    assert.equal(svg.includes('<svg'), true, 'Must contain root svg tag');
    assert.equal(svg.includes('width="285.46"'), true, 'Must declare explicit width for Firefox/Safari canvas drawImage');
    assert.equal(svg.includes('height="138.8"'), true, 'Must declare explicit height for Firefox/Safari canvas drawImage');
    assert.equal(svg.includes('#14539E'), true, 'Must use official NEPALPAY Blue fill');
    assert.equal(svg.includes('#ED1C24'), true, 'Must use official NEPALPAY Red fill');
    assert.equal(svg.includes('<path d='), true, 'Must render vector paths');
    assert.equal(/<script|foreignObject|javascript:|on[a-z]+\s*=/i.test(svg), false, 'SVG must contain zero executable or unsafe content');
});

test('Popup hash parser & modal checkout lifecycle enforce strict format and safe teardown', () => {
    const valid = checkout.parsePopupHash('#nepalpay-qr-pay=10042.wc_order_AbCdEf12345');
    assert.deepEqual(valid, { orderId: 10042, orderKey: 'wc_order_AbCdEf12345' });

    const fullUrl = checkout.parsePopupHash('https://merchant.example.com/checkout/#nepalpay-qr-pay=99.wc_order_99KEYabc');
    assert.deepEqual(fullUrl, { orderId: 99, orderKey: 'wc_order_99KEYabc' });

    assert.equal(checkout.parsePopupHash('#nepalpay-qr-pay=0.wc_order_abc123'), null, 'Rejects zero order_id');
    assert.equal(checkout.parsePopupHash('#nepalpay-qr-pay=12:wc_order_abc123'), null, 'Rejects colon separator');
    assert.equal(checkout.parsePopupHash('#nepalpay-qr-pay=12.abc'), null, 'Rejects short order_key');
    assert.equal(checkout.parsePopupHash('#nepalpay-qr-pay=12.<script>alert(1)</script>'), null, 'Rejects XSS in hash');
    assert.equal(checkout.parsePopupHash('#other-hash'), null, 'Ignores unrelated hashes');

    const src = fs.readFileSync(path.resolve(__dirname, '../../assets/js/nepalpay-qr-checkout.js'), 'utf8');
    assert.equal(src.includes('history.replaceState'), true, 'Must scrub order_key hash from browser history');
    assert.equal(src.includes('isDestroyed'), true, 'Must guard in-flight async updates after modal close');
    assert.equal(src.includes('resolved.origin === root.location.origin'), true, 'Must enforce same-origin redirect verification');
});

test('WooCommerce modal widget initiates /initiate even when client amount is empty string', async () => {
    const makeNode = () => ({
        style: {},
        className: '',
        textContent: '',
        innerHTML: '',
        disabled: false,
        children: [],
        appendChild(c) { this.children.push(c); },
        addEventListener() {},
    });
    const slots = {
        '.nepalpay-qr-stage': makeNode(),
        '.nepalpay-qr-box': makeNode(),
        '.nepalpay-qr-desc': makeNode(),
        '.nepalpay-display-amount': makeNode(),
        '.nepalpay-display-ref': makeNode(),
        '.nepalpay-status-banner': makeNode(),
        '.nepalpay-status-text': makeNode(),
        '.nepalpay-countdown': makeNode(),
        '.nepalpay-check-status-btn': makeNode(),
        '.nepalpay-regen-btn': makeNode(),
        '.nepalpay-error-box': makeNode(),
    };
    const attrs = {
        'data-nepalpay-config': JSON.stringify({
            widgetId: 'nepalpay-qr-modal-10042',
            autoStart: true,
            initiateUrl: 'https://merchant.example.com/wp-json/nepalpay-qr/v1/initiate',
            verifyUrl: 'https://merchant.example.com/wp-json/nepalpay-qr/v1/verify',
            orderId: 10042,
            orderKey: 'wc_order_test123',
            amount: '',
            fixedAmount: true,
            reference: '#10042',
            formToken: '',
            wsWindowSec: 180,
            watchMode: 'poll_only',
        }),
    };
    const container = {
        getAttribute: (k) => attrs[k] ?? null,
        setAttribute: (k, v) => { attrs[k] = v; },
        querySelector: (sel) => slots[sel] || null,
    };

    const origFetch = globalThis.fetch;
    const origDoc = globalThis.document;
    const fetchCalls = [];
    globalThis.document = { createElement: () => makeNode() };
    globalThis.fetch = async (url, opts) => {
        fetchCalls.push({ url, body: JSON.parse(opts.body) });
        return {
            ok: true,
            status: 200,
            text: async () => JSON.stringify({
                bill_number: 'WC10042T1',
                order_number: '10042',
                amount: '249.00',
                status: 'pending',
                qr_image: 'data:image/png;base64,iVBORw0KGgo=',
                qr_string: '',
                tx_token: '9999999999.abc',
                watch_mode: 'poll_only',
                ws_window_seconds: 180,
            }),
        };
    };

    let ctrl = null;
    try {
        ctrl = checkout.initWidget(container);
        await new Promise((r) => setImmediate(r));
        assert.equal(fetchCalls.length, 1, 'WooCommerce modal must invoke POST /initiate');
        assert.equal(fetchCalls[0].url, 'https://merchant.example.com/wp-json/nepalpay-qr/v1/initiate');
        assert.equal(fetchCalls[0].body.order_id, 10042);
        assert.equal(fetchCalls[0].body.order_key, 'wc_order_test123');
        assert.equal(slots['.nepalpay-display-amount'].textContent, 'NPR 249.00');
        assert.equal(slots['.nepalpay-display-ref'].textContent, 'WC10042T1');
        assert.equal(slots['.nepalpay-qr-desc'].textContent, 'Order #10042');
    } finally {
        if (ctrl) ctrl.destroy();
        globalThis.fetch = origFetch;
        if (origDoc === undefined) {
            delete globalThis.document;
        } else {
            globalThis.document = origDoc;
        }
    }
});

test('QR encoder emits row-6/col-6 alignment patterns and passes full ISO 18004 decode across V1..V14', () => {
    const ALIGN = {
        1: [],
        2: [6, 18],
        7: [6, 22, 38],
        10: [6, 28, 50],
        14: [6, 26, 46, 66],
    };
    const SPEC = {
        1:  [26,  10, 1, 16, 0, 0],
        2:  [44,  16, 1, 28, 0, 0],
        7:  [196, 18, 4, 31, 0, 0],
        10: [346, 26, 4, 43, 1, 44],
        14: [581, 24, 4, 40, 5, 41],
    };

    const samples = [
        { ver: 1, text: 'HELLO123' },
        { ver: 2, text: 'NPR_TEST_PAYLOAD_25BYTES!' },
        { ver: 7, text: '000201010212' + 'B'.repeat(95) + '6304ABCD' },
        { ver: 10, text: '00020101021229270023NCHL000003010301TEST12352044816530352454042.4956040.005802NP5920SAMPLE MERCHANT CORP6003KTM62880118WC10099T450157ABCD0306Store10709Terminal10812Bill payment512300192611250012879905SDC63041234' },
        { ver: 14, text: '000201010212' + 'A'.repeat(320) + '6304ABCD' },
    ];

    for (const sample of samples) {
        const { version, size, grid } = qrEncoder.encodeMatrix(sample.text);
        assert.equal(version, sample.ver, `Expected QR version ${sample.ver}`);

        const cs = ALIGN[version];
        const reserved = Array.from({ length: size }, () => new Uint8Array(size));
        const markR = (r, c) => { if (r >= 0 && r < size && c >= 0 && c < size) reserved[r][c] = 1; };
        for (const [t, l] of [[0, 0], [0, size - 7], [size - 7, 0]]) {
            for (let dr = -1; dr <= 7; dr++) for (let dc = -1; dc <= 7; dc++) markR(t + dr, l + dc);
        }
        for (let i = 8; i < size - 8; i++) { markR(6, i); markR(i, 6); }

        for (let a = 0; a < cs.length; a++) {
            for (let b = 0; b < cs.length; b++) {
                if ((a === 0 && b === 0) || (a === 0 && b === cs.length - 1) || (a === cs.length - 1 && b === 0)) continue;
                const cr = cs[a], cc = cs[b];
                for (let dr = -2; dr <= 2; dr++) {
                    for (let dc = -2; dc <= 2; dc++) {
                        markR(cr + dr, cc + dc);
                        const want = Math.max(Math.abs(dr), Math.abs(dc)) !== 1 ? 1 : 0;
                        assert.equal(grid[cr + dr][cc + dc], want, `V${version} alignment (${cr},${cc}) offset (${dr},${dc})`);
                    }
                }
            }
        }

        markR(size - 8, 8);
        for (let f = 0; f < 9; f++) { if (f !== 6) { markR(8, f); markR(f, 8); } }
        for (let f = 0; f < 8; f++) { markR(8, size - 1 - f); markR(size - 1 - f, 8); }
        if (version >= 7) {
            for (let vi = 0; vi < 18; vi++) {
                const vr = Math.floor(vi / 3), vc = size - 11 + (vi % 3);
                markR(vr, vc); markR(vc, vr);
            }
        }

        let fmt1 = 0;
        for (let c = 0; c <= 5; c++) fmt1 = (fmt1 << 1) | grid[8][c];
        fmt1 = (fmt1 << 1) | grid[8][7];
        fmt1 = (fmt1 << 1) | grid[8][8];
        fmt1 = (fmt1 << 1) | grid[7][8];
        for (let r = 5; r >= 0; r--) fmt1 = (fmt1 << 1) | grid[r][8];

        let fmt2 = 0;
        for (let r = size - 1; r >= size - 7; r--) fmt2 = (fmt2 << 1) | grid[r][8];
        for (let c = size - 8; c <= size - 1; c++) fmt2 = (fmt2 << 1) | grid[8][c];
        assert.equal(fmt1, fmt2, `V${version} format copies must match`);

        const maskId = ((fmt1 ^ 0x5412) >> 10) & 0x7;
        const maskFn = (id, r, c) => {
            if (id === 0) return (r + c) % 2 === 0;
            if (id === 1) return r % 2 === 0;
            if (id === 2) return c % 3 === 0;
            if (id === 3) return (r + c) % 3 === 0;
            if (id === 4) return (Math.floor(r / 2) + Math.floor(c / 3)) % 2 === 0;
            if (id === 5) return ((r * c) % 2) + ((r * c) % 3) === 0;
            if (id === 6) return (((r * c) % 2) + ((r * c) % 3)) % 2 === 0;
            return (((r + c) % 2) + ((r * c) % 3)) % 2 === 0;
        };

        const bits = [];
        let upward = true;
        for (let right = size - 1; right >= 1; right -= 2) {
            if (right === 6) right = 5;
            for (let step = 0; step < size; step++) {
                const r = upward ? (size - 1 - step) : step;
                for (let dx = 0; dx < 2; dx++) {
                    const c = right - dx;
                    if (reserved[r][c]) continue;
                    bits.push(grid[r][c] ^ (maskFn(maskId, r, c) ? 1 : 0));
                }
            }
            upward = !upward;
        }

        const spec = SPEC[version];
        assert.equal(Math.floor(bits.length / 8), spec[0], `V${version} exact total codeword capacity`);

        const cw = [];
        for (let i = 0; i + 8 <= bits.length; i += 8) {
            let v = 0;
            for (let k = 0; k < 8; k++) v = (v << 1) | bits[i + k];
            cw.push(v);
        }

        const totalBlocks = spec[2] + spec[4];
        const blocks = Array.from({ length: totalBlocks }, () => []);
        const ecBlocks = Array.from({ length: totalBlocks }, () => []);
        let p = 0;
        for (let c = 0; c < spec[3]; c++) for (let b = 0; b < totalBlocks; b++) blocks[b].push(cw[p++]);
        for (let c = spec[3]; c < spec[5]; c++) for (let b = spec[2]; b < totalBlocks; b++) blocks[b].push(cw[p++]);
        for (let c = 0; c < spec[1]; c++) for (let b = 0; b < totalBlocks; b++) ecBlocks[b].push(cw[p++]);

        for (let b = 0; b < totalBlocks; b++) {
            const rem = qrEncoder.rsEncode(new Uint8Array([...blocks[b], ...ecBlocks[b]]), spec[1]);
            assert.deepEqual(Array.from(rem), new Array(spec[1]).fill(0), `V${version} block ${b} RS zero remainder`);
        }

        const dataBits = [];
        for (const byte of blocks.flat()) {
            for (let k = 7; k >= 0; k--) dataBits.push((byte >> k) & 1);
        }
        let bitPos = 0;
        const readBits = (n) => {
            let v = 0;
            for (let i = 0; i < n; i++) v = (v << 1) | dataBits[bitPos++];
            return v;
        };
        assert.equal(readBits(4), 0b0100, `V${version} Byte mode indicator`);
        const byteCount = readBits(version <= 9 ? 8 : 16);
        const outBytes = [];
        for (let i = 0; i < byteCount; i++) outBytes.push(readBits(8));
        assert.equal(Buffer.from(outBytes).toString('utf8'), sample.text, `V${version} round-trip payload exact match`);
    }
});

test('shouldUsePopupMode enforces dedicated_page default, smart_auto viewport split, and popup_always', () => {
    assert.equal(checkout.shouldUsePopupMode({ displayMode: 'dedicated_page' }, 1440), false);
    assert.equal(checkout.shouldUsePopupMode({ displayMode: 'dedicated_page' }, 390), false);
    assert.equal(checkout.shouldUsePopupMode({ displayMode: 'popup_always' }, 390), true);
    assert.equal(checkout.shouldUsePopupMode({ displayMode: 'smart_auto' }, 1280), true);
    assert.equal(checkout.shouldUsePopupMode({ displayMode: 'smart_auto' }, 390), false);
});

test('Foreground wake-up, branded PNG save, and listener teardown protections exist in checkout JS', () => {
    const src = fs.readFileSync(path.resolve(__dirname, '../../assets/js/nepalpay-qr-checkout.js'), 'utf8');
    assert.equal(src.includes('visibilitychange'), true, 'Must listen for visibilitychange when returning from banking app');
    assert.equal(src.includes('pageshow'), true, 'Must listen for pageshow bfcache restore');
    assert.equal(src.includes('deadlineMs'), true, 'Countdown must use wall-clock timestamps to survive background sleep');
    assert.equal(src.includes('buildBrandedQrPngBlob'), true, 'Must synthesize branded QR PNG locally on canvas');
    assert.equal(src.includes('navigator.canShare'), true, 'Must support iOS Photos save via Web Share files API');
    assert.equal(src.includes('nepalpay_qr_saved_'), true, 'Must persist QR-saved marker for same-session warning');
    assert.equal(src.includes('removeEventListener(\'visibilitychange\''), true, 'Must clean up visibilitychange listener on modal teardown');
});

test('Widget disables save button and clears transient save/return UI when payment completes or fails', async () => {
    const makeNode = () => ({
        style: {},
        className: '',
        textContent: '',
        innerHTML: '',
        disabled: false,
        children: [],
        classList: {
            add() {},
            remove() {},
        },
        appendChild(c) { this.children.push(c); },
        addEventListener(evt, fn) {
            this._listeners = this._listeners || {};
            this._listeners[evt] = fn;
        },
        querySelector() { return null; },
    });
    const slots = {
        '.nepalpay-qr-stage': makeNode(),
        '.nepalpay-qr-box': makeNode(),
        '.nepalpay-qr-desc': makeNode(),
        '.nepalpay-display-amount': makeNode(),
        '.nepalpay-display-ref': makeNode(),
        '.nepalpay-status-banner': makeNode(),
        '.nepalpay-status-text': makeNode(),
        '.nepalpay-countdown': makeNode(),
        '.nepalpay-check-status-btn': makeNode(),
        '.nepalpay-regen-btn': makeNode(),
        '.nepalpay-save-qr-btn': makeNode(),
        '.nepalpay-save-preview': makeNode(),
        '.nepalpay-return-hint': makeNode(),
        '.nepalpay-error-box': makeNode(),
    };
    const attrs = {
        'data-nepalpay-config': JSON.stringify({
            widgetId: 'nepalpay-qr-term-1',
            autoStart: true,
            initiateUrl: 'https://merchant.example.com/wp-json/nepalpay-qr/v1/initiate',
            verifyUrl: 'https://merchant.example.com/wp-json/nepalpay-qr/v1/verify',
            orderId: 500,
            orderKey: 'wc_order_term500',
            amount: '100.00',
            fixedAmount: true,
            reference: '#500',
            formToken: '',
            wsWindowSec: 180,
            watchMode: 'poll_only',
        }),
    };
    const container = {
        getAttribute: (k) => attrs[k] ?? null,
        setAttribute: (k, v) => { attrs[k] = v; },
        querySelector: (sel) => slots[sel] || null,
    };

    const origFetch = globalThis.fetch;
    const origDoc = globalThis.document;
    globalThis.document = { createElement: () => makeNode() };
    let verifyStatus = 'completed';
    globalThis.fetch = async (url) => {
        if (url.endsWith('/initiate')) {
            return {
                ok: true,
                status: 200,
                text: async () => JSON.stringify({
                    bill_number: 'WC500T1',
                    order_number: '500',
                    amount: '100.00',
                    status: 'pending',
                    qr_image: 'data:image/png;base64,iVBORw0KGgo=',
                    qr_string: '',
                    tx_token: '9999999999.tok',
                    watch_mode: 'poll_only',
                    ws_window_seconds: 180,
                }),
            };
        }
        return {
            ok: true,
            status: 200,
            text: async () => JSON.stringify({
                status: verifyStatus,
                redirect_url: verifyStatus === 'completed' ? 'https://merchant.example.com/checkout/order-received/500/' : '',
            }),
        };
    };

    let ctrl = null;
    try {
        ctrl = checkout.initWidget(container);
        await new Promise((r) => setImmediate(r));
        assert.equal(slots['.nepalpay-save-qr-btn'].disabled, false, 'Save button must be enabled while QR is pending');
        slots['.nepalpay-return-hint'].style.display = 'block';
        slots['.nepalpay-save-preview'].style.display = 'block';

        // Trigger check-status click -> /verify resolves completed
        slots['.nepalpay-check-status-btn']._listeners.click();
        await new Promise((r) => setImmediate(r));
        assert.equal(slots['.nepalpay-save-qr-btn'].disabled, true, 'Save button must disable after completion');
        assert.equal(slots['.nepalpay-return-hint'].style.display, 'none', 'Return hint must hide after completion');
        assert.equal(slots['.nepalpay-save-preview'].style.display, 'none', 'Inline save preview must clear after completion');
        assert.equal(ctrl.getStatus(), 'completed');
    } finally {
        if (ctrl) ctrl.destroy();
        globalThis.fetch = origFetch;
        if (origDoc === undefined) {
            delete globalThis.document;
        } else {
            globalThis.document = origDoc;
        }
    }
});

test('parseJsonLenient extracts valid JSON despite leading PHP/WordPress notices and rejects HTML error pages', () => {
    const dirtyResponse = '<br />\n<b>Notice</b>:  Function _load_textdomain_just_in_time was called <strong>incorrectly</strong> in {main}<br />\n{"bill_number":"WC123","qr_string":"000201010212"}';
    const parsed = checkout.parseJsonLenient(dirtyResponse);
    assert.equal(parsed.bill_number, 'WC123');
    assert.equal(parsed.qr_string, '000201010212');

    assert.deepEqual(checkout.parseJsonLenient('<html><body>502 Bad Gateway</body></html>'), {});
    assert.deepEqual(checkout.parseJsonLenient(''), {});
});
