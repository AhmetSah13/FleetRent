// k6 load test: read-only vehicle listing (GET /api/cars).
// Run against an ISOLATED LOCAL API only (see scripts/run-api-checks.sh).
//
// The public-api rate limit is 60 requests/minute per IP, so the workload is
// paced at 45 requests/minute (constant arrival rate) to stay below it.
import http from 'k6/http';
import { check } from 'k6';

const BASE_URL = __ENV.BASE_URL || 'http://127.0.0.1:8090/api';
// Lenient default: the local stack is a PHP built-in dev server on a Docker Desktop bind mount (no opcache).
const P95_MS = Number(__ENV.P95_MS || 3000);

export const options = {
  scenarios: {
    vehicle_listing: {
      executor: 'constant-arrival-rate',
      rate: 45,
      timeUnit: '1m',
      duration: __ENV.DURATION || '60s',
      preAllocatedVUs: 2,
      maxVUs: 5,
    },
  },
  thresholds: {
    http_req_failed: ['rate<0.01'], // error rate
    http_req_duration: [`p(95)<${P95_MS}`], // p95 latency (ms)
    checks: ['rate>0.99'],
  },
};

export default function () {
  const res = http.get(`${BASE_URL}/cars?per_page=15`, { headers: { Accept: 'application/json' } });
  check(res, {
    'status is 200': (r) => r.status === 200,
    'success envelope': (r) => r.json('success') === true,
    'data is an array': (r) => Array.isArray(r.json('data')),
  });
}
