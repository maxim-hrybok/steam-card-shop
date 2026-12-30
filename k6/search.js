import http from 'k6/http';
import { check, sleep } from 'k6';

let engine = 'meilisearch';
if (__ENV.ENGINE) {
    engine = __ENV.ENGINE;
}

let baseUrl = 'http://nginx/api/search';
if (engine === 'sql') {
    baseUrl = 'http://nginx/api/search-sql';
}

const queries = [
    'q=Steam',
    'q=Cyberpunk',
    'q=Dark%20Souls%20III',
    'q=cyberpnk',
    'q=Witchr',
    'q=Elden',
    'q=Edition',
    'q=zzzznotfound',
    'category=rpg&platform=Steam&in_stock=1',
    'q=Gift%20Card&max_price=40&sort=price:asc&in_stock=1',
];

export const options = {
    vus: 50,
    duration: '20s',
};

export default function () {
    const query = queries[(__VU + __ITER) % queries.length];
    const res = http.get(`${baseUrl}?${query}`);

    check(res, {
        'status is 200': function (r) {
            return r.status === 200;
        },
    });

    sleep(0.2);
}