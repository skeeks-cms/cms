/**
 * The invisible browser check of login codes (skeeks\cms\auth\AuthCodeGuard).
 *
 * Works as a jQuery transport for the login URLs only: before such a request is sent, the browser takes a one-time
 * task, solves it and adds the answer to the data. Templates and scripts of the login form need no changes.
 */
(function ($) {
    'use strict';

    if (window.sxAuthProtectionReady) {
        return;
    }
    window.sxAuthProtectionReady = true;

    var K = [
        0x428a2f98, 0x71374491, 0xb5c0fbcf, 0xe9b5dba5, 0x3956c25b, 0x59f111f1, 0x923f82a4, 0xab1c5ed5,
        0xd807aa98, 0x12835b01, 0x243185be, 0x550c7dc3, 0x72be5d74, 0x80deb1fe, 0x9bdc06a7, 0xc19bf174,
        0xe49b69c1, 0xefbe4786, 0x0fc19dc6, 0x240ca1cc, 0x2de92c6f, 0x4a7484aa, 0x5cb0a9dc, 0x76f988da,
        0x983e5152, 0xa831c66d, 0xb00327c8, 0xbf597fc7, 0xc6e00bf3, 0xd5a79147, 0x06ca6351, 0x14292967,
        0x27b70a85, 0x2e1b2138, 0x4d2c6dfc, 0x53380d13, 0x650a7354, 0x766a0abb, 0x81c2c92e, 0x92722c85,
        0xa2bfe8a1, 0xa81a664b, 0xc24b8b70, 0xc76c51a3, 0xd192e819, 0xd6990624, 0xf40e3585, 0x106aa070,
        0x19a4c116, 0x1e376c08, 0x2748774c, 0x34b0bcb5, 0x391c0cb3, 0x4ed8aa4a, 0x5b9cca4f, 0x682e6ff3,
        0x748f82ee, 0x78a5636f, 0x84c87814, 0x8cc70208, 0x90befffa, 0xa4506ceb, 0xbef9a3f7, 0xc67178f2
    ];

    /** SHA-256 of an ASCII string as hex (the task strings are ASCII only). */
    function sha256(ascii) {
        var H = [0x6a09e667, 0xbb67ae85, 0x3c6ef372, 0xa54ff53a, 0x510e527f, 0x9b05688c, 0x1f83d9ab, 0x5be0cd19];
        var l = ascii.length, words = [], w = new Array(64), i, j;
        for (i = 0; i < l; i++) {
            words[i >> 2] |= (ascii.charCodeAt(i) & 0xff) << ((3 - (i % 4)) * 8);
        }
        words[l >> 2] |= 0x80 << ((3 - (l % 4)) * 8);
        var n = (((l + 8) >> 6) + 1) * 16;
        words[n - 1] = l * 8;

        for (j = 0; j < n; j += 16) {
            var a = H[0], b = H[1], c = H[2], d = H[3], e = H[4], f = H[5], g = H[6], h = H[7];
            for (i = 0; i < 64; i++) {
                if (i < 16) {
                    w[i] = words[j + i] | 0;
                } else {
                    var x = w[i - 15], y = w[i - 2];
                    var s0 = ((x >>> 7) | (x << 25)) ^ ((x >>> 18) | (x << 14)) ^ (x >>> 3);
                    var s1 = ((y >>> 17) | (y << 15)) ^ ((y >>> 19) | (y << 13)) ^ (y >>> 10);
                    w[i] = (w[i - 16] + s0 + w[i - 7] + s1) | 0;
                }
                var S1 = ((e >>> 6) | (e << 26)) ^ ((e >>> 11) | (e << 21)) ^ ((e >>> 25) | (e << 7));
                var ch = (e & f) ^ (~e & g);
                var t1 = (h + S1 + ch + K[i] + w[i]) | 0;
                var S0 = ((a >>> 2) | (a << 30)) ^ ((a >>> 13) | (a << 19)) ^ ((a >>> 22) | (a << 10));
                var maj = (a & b) ^ (a & c) ^ (b & c);
                var t2 = (S0 + maj) | 0;
                h = g; g = f; f = e; e = (d + t1) | 0; d = c; c = b; b = a; a = (t1 + t2) | 0;
            }
            H[0] = (H[0] + a) | 0; H[1] = (H[1] + b) | 0; H[2] = (H[2] + c) | 0; H[3] = (H[3] + d) | 0;
            H[4] = (H[4] + e) | 0; H[5] = (H[5] + f) | 0; H[6] = (H[6] + g) | 0; H[7] = (H[7] + h) | 0;
        }

        var hex = '';
        for (i = 0; i < 8; i++) {
            hex += ('00000000' + (H[i] >>> 0).toString(16)).slice(-8);
        }
        return hex;
    }

    var state = null;

    function solve(task) {
        return new Promise(function (resolve) {
            var number = 0, max = parseInt(task.max, 10) || 0;
            (function step() {
                var end = Math.min(number + 2000, max + 1);
                for (; number < end; number++) {
                    if (sha256(task.nonce + '.' + number) === task.challenge) {
                        resolve(JSON.stringify({
                            nonce: task.nonce, time: task.time, challenge: task.challenge, signature: task.signature, number: number
                        }));
                        return;
                    }
                }
                if (number > max) {
                    resolve('');
                    return;
                }
                setTimeout(step, 0);
            })();
        });
    }

    /** A ready or running task; a failed or old one is replaced by a new one. */
    function prepare() {
        if (state && (!state.expires || state.expires > Date.now())) {
            return state.promise;
        }
        var current = state = {expires: 0, promise: null};
        current.promise = new Promise(function (resolve) {
            $.ajax({url: window.sxAuthProtection.challengeUrl, dataType: 'json', cache: false, global: false, timeout: 10000})
                .done(function (task) {
                    if (!task || !task.nonce) {
                        resolve('');
                        return;
                    }
                    current.expires = Date.now() + (task.ttl - 60) * 1000;
                    solve(task).then(resolve);
                })
                .fail(function () {
                    resolve('');
                });
        }).then(function (answer) {
            if (!answer && state === current) {
                state = null;
            }
            return answer;
        });
        return current.promise;
    }

    function path(url) {
        var a = document.createElement('a');
        a.href = url;
        return a.pathname.replace(/\/+$/, '') + (/[?&]r=/.test(a.search) ? a.search : '');
    }

    function isProtected(url) {
        var opts = window.sxAuthProtection;
        return !!opts && $.inArray(path(url), $.map(opts.urls, path)) !== -1;
    }

    // The task is solved while the visitor types, so the sending usually waits for nothing.
    $(document).on('focusin', '.sx-auth-widget', function () {
        if (window.sxAuthProtection) {
            prepare();
        }
    });

    $.ajaxTransport('+*', function (options) {
        if (String(options.type).toUpperCase() !== 'POST' || options.crossDomain || !isProtected(options.url)) {
            return;
        }
        var xhr = null, aborted = false;
        return {
            send: function (headers, complete) {
                prepare().then(function (answer) {
                    state = null; // one task — one request
                    if (aborted) {
                        return;
                    }
                    var name = window.sxAuthProtection.param, data = options.data;
                    if (window.FormData && data instanceof window.FormData) {
                        data.append(name, answer);
                    } else {
                        data = (data ? data + '&' : '') + encodeURIComponent(name) + '=' + encodeURIComponent(answer);
                    }
                    xhr = new XMLHttpRequest();
                    xhr.open('POST', options.url, true);
                    $.each(headers, function (key, value) {
                        xhr.setRequestHeader(key, value);
                    });
                    if (!headers['X-Requested-With']) {
                        xhr.setRequestHeader('X-Requested-With', 'XMLHttpRequest');
                    }
                    xhr.onload = function () {
                        complete(xhr.status, xhr.statusText, {text: xhr.responseText}, xhr.getAllResponseHeaders());
                    };
                    xhr.onerror = function () {
                        complete(0, 'error');
                    };
                    xhr.send(data);
                });
            },
            abort: function () {
                aborted = true;
                if (xhr) {
                    xhr.abort();
                }
            }
        };
    });
})(jQuery);
