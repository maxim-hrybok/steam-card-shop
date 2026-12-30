import http from 'k6/http';
import { check } from 'k6';
import { Counter } from 'k6/metrics';

const reservedCount = new Counter('orders_reserved_201');
const conflictCount = new Counter('orders_out_of_stock_409');
const unexpectedCount = new Counter('orders_unexpected_error');

export const options = {
    scenarios: {
        race_100_for_20: {
            executor: 'per-vu-iterations',
            vus: 100,
            iterations: 1,
            maxDuration: '30s',
        },
    },
};

export default function () {
    const res = http.post('http://nginx/api/benchmark/reserve/1');

    if (res.status === 201) {
        reservedCount.add(1);
    } else if (res.status === 409) {
        conflictCount.add(1);
    } else {
        unexpectedCount.add(1);
    }

    check(res, {
        'status is 201 or 409 (no 500s)': (r) => r.status === 201 || r.status === 409,
    });
}