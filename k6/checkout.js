import http from 'k6/http';
import { check, sleep } from 'k6';

let mode = 'async';
if (__ENV.MODE) {
    mode = __ENV.MODE;
}

let smtpDelayMs = '2000';
if (__ENV.SMTP_DELAY_MS) {
    smtpDelayMs = __ENV.SMTP_DELAY_MS;
}

export const options = {
    vus: 15,
    duration: '15s',
};

export default function () {
    let offset = 2;
    if (mode === 'sync') {
        offset = 5002;
    }

    // Give each VU/iteration its own product ID and skip multiples of 20 (seeded with 0 stock)
    let productId = offset + ((__VU - 1) * 200) + (__ITER * 2);
    if (productId % 20 === 0) {
        productId += 1;
    }

    const url = `http://nginx/api/benchmark/checkout-compare?mode=${mode}&smtp_delay_ms=${smtpDelayMs}&product_id=${productId}`;
    const res = http.post(url);

    check(res, {
        'checkout returned 201': function (r) {
            return r.status === 201;
        },
    });

    sleep(0.3);
}