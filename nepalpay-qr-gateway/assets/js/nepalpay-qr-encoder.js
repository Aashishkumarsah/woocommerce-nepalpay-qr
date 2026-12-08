/**
 * Self-contained ISO/IEC 18004 QR Code SVG generator (Byte mode, EC Level L/M, Versions 1..16).
 * Used locally in browser when NCHL generateQR returns raw EMVCo qrString without qrImage,
 * ensuring payment payloads never leave the site to third-party QR image services.
 */
(function (root) {
    'use strict';

    // Capacity & Reed-Solomon block definitions for Versions 1..16 at Error Correction Level M.
    // Format: [totalCodewords, ecCodewordsPerBlock, numBlocksGroup1, dataCwGroup1, numBlocksGroup2, dataCwGroup2]
    var EC_M_TABLE = {
        1:  [26,  10, 1, 16, 0, 0],
        2:  [44,  16, 1, 28, 0, 0],
        3:  [70,  26, 1, 44, 0, 0],
        4:  [100, 18, 2, 32, 0, 0],
        5:  [134, 24, 2, 43, 0, 0],
        6:  [172, 16, 4, 27, 0, 0],
        7:  [196, 18, 4, 31, 0, 0],
        8:  [242, 22, 2, 38, 2, 39],
        9:  [292, 22, 3, 36, 2, 37],
        10: [346, 26, 4, 43, 1, 44],
        11: [404, 30, 1, 50, 4, 51],
        12: [466, 22, 6, 36, 2, 37],
        13: [532, 22, 8, 37, 1, 38],
        14: [581, 24, 4, 40, 5, 41],
        15: [655, 24, 5, 41, 5, 42],
        16: [733, 28, 7, 45, 3, 46]
    };

    var ALIGNMENT_CENTERS = {
        1: [],
        2: [6, 18],
        3: [6, 22],
        4: [6, 26],
        5: [6, 30],
        6: [6, 34],
        7: [6, 22, 38],
        8: [6, 24, 42],
        9: [6, 26, 46],
        10: [6, 28, 50],
        11: [6, 30, 54],
        12: [6, 32, 58],
        13: [6, 34, 62],
        14: [6, 26, 46, 66],
        15: [6, 26, 48, 70],
        16: [6, 26, 50, 74]
    };

    var GF_EXP = new Uint8Array(512);
    var GF_LOG = new Uint8Array(256);
    (function initGaloisField() {
        var x = 1;
        for (var i = 0; i < 255; i++) {
            GF_EXP[i] = x;
            GF_LOG[x] = i;
            x <<= 1;
            if (x & 0x100) x ^= 0x11d;
        }
        for (var j = 255; j < 512; j++) {
            GF_EXP[j] = GF_EXP[j - 255];
        }
    })();

    function gfMul(a, b) {
        if (a === 0 || b === 0) return 0;
        return GF_EXP[GF_LOG[a] + GF_LOG[b]];
    }

    function rsGeneratorPoly(degree) {
        var poly = [1];
        for (var i = 0; i < degree; i++) {
            var next = new Array(poly.length + 1).fill(0);
            var factor = GF_EXP[i];
            for (var j = 0; j < poly.length; j++) {
                next[j] ^= poly[j];
                next[j + 1] ^= gfMul(poly[j], factor);
            }
            poly = next;
        }
        return poly;
    }

    function rsEncode(data, ecCount) {
        var gen = rsGeneratorPoly(ecCount);
        var msg = new Uint8Array(data.length + ecCount);
        msg.set(data, 0);
        for (var i = 0; i < data.length; i++) {
            var coef = msg[i];
            if (coef !== 0) {
                for (var j = 0; j < gen.length; j++) {
                    msg[i + j] ^= gfMul(gen[j], coef);
                }
            }
        }
        return msg.slice(data.length);
    }

    function utf8Bytes(str) {
        if (typeof TextEncoder !== 'undefined') {
            return Array.from(new TextEncoder().encode(str));
        }
        var out = [];
        for (var i = 0; i < str.length; i++) {
            var code = str.charCodeAt(i);
            if (code < 0x80) out.push(code);
            else if (code < 0x800) out.push(0xc0 | (code >> 6), 0x80 | (code & 0x3f));
            else out.push(0xe0 | (code >> 12), 0x80 | ((code >> 6) & 0x3f), 0x80 | (code & 0x3f));
        }
        return out;
    }

    function chooseVersion(byteLen) {
        for (var v = 1; v <= 16; v++) {
            var spec = EC_M_TABLE[v];
            var totalDataCw = spec[2] * spec[3] + spec[4] * spec[5];
            var countBits = v <= 9 ? 8 : 16;
            var availableBits = totalDataCw * 8 - 4 - countBits;
            if (byteLen * 8 <= availableBits) return v;
        }
        throw new Error('QR payload exceeds max Version 16 capacity.');
    }

    function buildCodewords(bytes, version) {
        var spec = EC_M_TABLE[version];
        var totalDataCw = spec[2] * spec[3] + spec[4] * spec[5];
        var bits = [];
        function pushBits(val, len) {
            for (var i = len - 1; i >= 0; i--) bits.push((val >>> i) & 1);
        }

        pushBits(0b0100, 4); // Byte mode
        pushBits(bytes.length, version <= 9 ? 8 : 16);
        for (var i = 0; i < bytes.length; i++) pushBits(bytes[i], 8);

        var maxBits = totalDataCw * 8;
        var termLen = Math.min(4, maxBits - bits.length);
        for (var t = 0; t < termLen; t++) bits.push(0);
        while (bits.length % 8 !== 0) bits.push(0);

        var dataCw = [];
        for (var b = 0; b < bits.length; b += 8) {
            var val = 0;
            for (var k = 0; k < 8; k++) val = (val << 1) | bits[b + k];
            dataCw.push(val);
        }
        var pad = [0xec, 0x11];
        var p = 0;
        while (dataCw.length < totalDataCw) {
            dataCw.push(pad[p % 2]);
            p++;
        }

        // Split into RS blocks and interleave.
        var ecPerBlock = spec[1];
        var blocks = [];
        var ecBlocks = [];
        var offset = 0;
        for (var g1 = 0; g1 < spec[2]; g1++) {
            var b1 = dataCw.slice(offset, offset + spec[3]);
            offset += spec[3];
            blocks.push(b1);
            ecBlocks.push(rsEncode(b1, ecPerBlock));
        }
        for (var g2 = 0; g2 < spec[4]; g2++) {
            var b2 = dataCw.slice(offset, offset + spec[5]);
            offset += spec[5];
            blocks.push(b2);
            ecBlocks.push(rsEncode(b2, ecPerBlock));
        }

        var result = [];
        var maxBlockLen = Math.max(spec[3], spec[5]);
        for (var c = 0; c < maxBlockLen; c++) {
            for (var idx = 0; idx < blocks.length; idx++) {
                if (c < blocks[idx].length) result.push(blocks[idx][c]);
            }
        }
        for (var ec = 0; ec < ecPerBlock; ec++) {
            for (var idx2 = 0; idx2 < ecBlocks.length; idx2++) {
                result.push(ecBlocks[idx2][ec]);
            }
        }
        return result;
    }

    function createMatrix(version) {
        var size = version * 4 + 17;
        var modules = Array.from({ length: size }, function () { return new Int8Array(size); });
        var reserved = Array.from({ length: size }, function () { return new Uint8Array(size); });

        function setFunc(r, c, dark) {
            if (r >= 0 && r < size && c >= 0 && c < size) {
                modules[r][c] = dark ? 1 : 0;
                reserved[r][c] = 1;
            }
        }

        function drawFinder(top, left) {
            for (var dr = -1; dr <= 7; dr++) {
                for (var dc = -1; dc <= 7; dc++) {
                    var r = top + dr;
                    var c = left + dc;
                    if (r < 0 || r >= size || c < 0 || c >= size) continue;
                    var isDark = (dr >= 0 && dr <= 6 && dc >= 0 && dc <= 6) &&
                        (dr === 0 || dr === 6 || dc === 0 || dc === 6 || (dr >= 2 && dr <= 4 && dc >= 2 && dc <= 4));
                    setFunc(r, c, isDark);
                }
            }
        }

        drawFinder(0, 0);
        drawFinder(0, size - 7);
        drawFinder(size - 7, 0);

        for (var i = 8; i < size - 8; i++) {
            setFunc(6, i, i % 2 === 0);
            setFunc(i, 6, i % 2 === 0);
        }

        var centers = ALIGNMENT_CENTERS[version];
        for (var a = 0; a < centers.length; a++) {
            for (var b = 0; b < centers.length; b++) {
                if ((a === 0 && b === 0)
                    || (a === 0 && b === centers.length - 1)
                    || (a === centers.length - 1 && b === 0)
                ) {
                    continue;
                }
                var cr = centers[a];
                var cc = centers[b];
                for (var dr2 = -2; dr2 <= 2; dr2++) {
                    for (var dc2 = -2; dc2 <= 2; dc2++) {
                        var dark = Math.max(Math.abs(dr2), Math.abs(dc2)) !== 1;
                        setFunc(cr + dr2, cc + dc2, dark);
                    }
                }
            }
        }

        // Dark module & reserve format info strips.
        setFunc(size - 8, 8, true);
        for (var f = 0; f < 9; f++) {
            if (f !== 6) {
                reserved[8][f] = 1;
                reserved[f][8] = 1;
            }
        }
        for (var f2 = 0; f2 < 8; f2++) {
            reserved[8][size - 1 - f2] = 1;
            reserved[size - 1 - f2][8] = 1;
        }

        // Reserve version info strips for versions >= 7.
        if (version >= 7) {
            var vInfo = version << 12;
            var rem = vInfo;
            for (var bit = 17; bit >= 12; bit--) {
                if ((rem >>> bit) & 1) rem ^= (0x1f25 << (bit - 12));
            }
            var vBits = vInfo | rem;
            for (var vi = 0; vi < 18; vi++) {
                var vDark = ((vBits >>> vi) & 1) === 1;
                var vr = Math.floor(vi / 3);
                var vc = size - 11 + (vi % 3);
                setFunc(vr, vc, vDark);
                setFunc(vc, vr, vDark);
            }
        }

        return { size: size, modules: modules, reserved: reserved };
    }

    function placeData(matrix, codewords) {
        var size = matrix.size;
        var bitIdx = 0;
        var totalBits = codewords.length * 8;
        var upward = true;

        for (var right = size - 1; right >= 1; right -= 2) {
            if (right === 6) right = 5;
            for (var step = 0; step < size; step++) {
                var r = upward ? (size - 1 - step) : step;
                for (var dx = 0; dx < 2; dx++) {
                    var c = right - dx;
                    if (matrix.reserved[r][c]) continue;
                    var dark = false;
                    if (bitIdx < totalBits) {
                        dark = ((codewords[bitIdx >>> 3] >>> (7 - (bitIdx & 7))) & 1) === 1;
                        bitIdx++;
                    }
                    matrix.modules[r][c] = dark ? 1 : 0;
                }
            }
            upward = !upward;
        }
    }

    function applyMaskAndFormat(matrix, maskId) {
        var size = matrix.size;
        var out = matrix.modules.map(function (row) { return Int8Array.from(row); });

        for (var r = 0; r < size; r++) {
            for (var c = 0; c < size; c++) {
                if (matrix.reserved[r][c]) continue;
                var invert = false;
                if (maskId === 0) invert = (r + c) % 2 === 0;
                else if (maskId === 1) invert = r % 2 === 0;
                else if (maskId === 2) invert = c % 3 === 0;
                else if (maskId === 3) invert = (r + c) % 3 === 0;
                else if (maskId === 4) invert = (Math.floor(r / 2) + Math.floor(c / 3)) % 2 === 0;
                else if (maskId === 5) invert = ((r * c) % 2) + ((r * c) % 3) === 0;
                else if (maskId === 6) invert = (((r * c) % 2) + ((r * c) % 3)) % 2 === 0;
                else invert = (((r + c) % 2) + ((r * c) % 3)) % 2 === 0;
                if (invert) out[r][c] ^= 1;
            }
        }

        // Format info: EC Level M (00) + 3-bit mask -> BCH(15,5) + mask 0x5412.
        // ISO/IEC 18004: bit 14 (MSB) at (8,0)/(size-1,8) down to bit 0 (LSB) at (0,8)/(8,size-1).
        var data = (0b00 << 3) | maskId;
        var rem = data << 10;
        for (var bit = 14; bit >= 10; bit--) {
            if ((rem >>> bit) & 1) rem ^= (0x537 << (bit - 10));
        }
        var fmt = ((data << 10) | rem) ^ 0x5412;

        // Top-left horizontal: bits 14..9 at (8,0..5), bit 8 at (8,7), bit 7 at (8,8).
        for (var cIdx = 0; cIdx <= 5; cIdx++) {
            out[8][cIdx] = (fmt >>> (14 - cIdx)) & 1;
        }
        out[8][7] = (fmt >>> 8) & 1;
        out[8][8] = (fmt >>> 7) & 1;

        // Top-left vertical: bit 6 at (7,8), bits 5..0 at (5..0,8).
        out[7][8] = (fmt >>> 6) & 1;
        for (var rIdx = 0; rIdx <= 5; rIdx++) {
            out[rIdx][8] = (fmt >>> rIdx) & 1;
        }

        // Bottom-left vertical: bits 14..8 at (size-1..size-7, 8).
        for (var bIdx = 0; bIdx <= 6; bIdx++) {
            out[size - 1 - bIdx][8] = (fmt >>> (14 - bIdx)) & 1;
        }

        // Top-right horizontal: bits 7..0 at (8, size-8..size-1).
        for (var trIdx = 0; trIdx <= 7; trIdx++) {
            out[8][size - 8 + trIdx] = (fmt >>> (7 - trIdx)) & 1;
        }

        return out;
    }

    function penaltyScore(grid) {
        var size = grid.length;
        var score = 0;
        for (var r = 0; r < size; r++) {
            var runR = 1;
            var runC = 1;
            for (var c = 1; c < size; c++) {
                runR = grid[r][c] === grid[r][c - 1] ? runR + 1 : (runR >= 5 ? (score += 3 + (runR - 5), 1) : 1);
                runC = grid[c][r] === grid[c - 1][r] ? runC + 1 : (runC >= 5 ? (score += 3 + (runC - 5), 1) : 1);
            }
            if (runR >= 5) score += 3 + (runR - 5);
            if (runC >= 5) score += 3 + (runC - 5);
        }
        for (var r2 = 0; r2 < size - 1; r2++) {
            for (var c2 = 0; c2 < size - 1; c2++) {
                var sum = grid[r2][c2] + grid[r2 + 1][c2] + grid[r2][c2 + 1] + grid[r2 + 1][c2 + 1];
                if (sum === 0 || sum === 4) score += 3;
            }
        }
        return score;
    }

    function encodeMatrix(text) {
        var bytes = utf8Bytes(String(text));
        var version = chooseVersion(bytes.length);
        var codewords = buildCodewords(bytes, version);
        var base = createMatrix(version);
        placeData(base, codewords);

        var bestGrid = null;
        var bestScore = Infinity;
        for (var m = 0; m < 8; m++) {
            var candidate = applyMaskAndFormat(base, m);
            var s = penaltyScore(candidate);
            if (s < bestScore) {
                bestScore = s;
                bestGrid = candidate;
            }
        }
        return { version: version, size: base.size, grid: bestGrid };
    }

    function toSvg(text, quietZone) {
        var qz = typeof quietZone === 'number' ? quietZone : 4;
        var encoded = encodeMatrix(text);
        var full = encoded.size + qz * 2;
        var paths = [];
        for (var r = 0; r < encoded.size; r++) {
            for (var c = 0; c < encoded.size; c++) {
                if (encoded.grid[r][c]) {
                    paths.push('M' + (c + qz) + ',' + (r + qz) + 'h1v1h-1z');
                }
            }
        }
        return '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 ' + full + ' ' + full + '" shape-rendering="crispEdges" role="img" aria-label="NEPALPAY Dynamic QR Code">' +
            '<rect width="100%" height="100%" fill="#ffffff"/>' +
            '<path d="' + paths.join('') + '" fill="#000000"/>' +
            '</svg>';
    }

    var api = {
        encodeMatrix: encodeMatrix,
        toSvg: toSvg,
        rsEncode: rsEncode
    };

    if (typeof module !== 'undefined' && module.exports) {
        module.exports = api;
    } else {
        root.NepalpayQREncoder = api;
    }
})(typeof window !== 'undefined' ? window : globalThis);
