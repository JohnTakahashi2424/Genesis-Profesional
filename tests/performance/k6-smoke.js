// Prueba corta de k6 para Génesis Profesional.
// Simula 10 personas usando el sistema durante 1 minuto.
import http from 'k6/http';
import { check, sleep } from 'k6';

const URL = __ENV.APP_URL;

export const options = {
  vus: 10,          // 10 usuarios virtuales a la vez
  duration: '1m',   // durante 1 minuto
  thresholds: {     // UMBRALES: si uno no se cumple, el pipeline queda en rojo
    http_req_duration: ['p(95)<2000'], // 95 de cada 100 respuestas en menos de 2 segundos
    http_req_failed: ['rate<0.01'],    // menos de 1 % de peticiones con error
    checks: ['rate>0.99'],             // más de 99 % de comprobaciones correctas
  },
};

export default function () {
  // 1. La página de inicio carga (front-end)
  const inicio = http.get(`${URL}/`);
  check(inicio, { 'la página de inicio responde 200': (r) => r.status === 200 });

  // 2. La API responde (back-end Laravel)
  const salud = http.get(`${URL}/api/health`);
  check(salud, {
    'la API responde 200': (r) => r.status === 200,
    'la API dice status ok': (r) => String(r.body).includes('"status":"ok"'),
  });

  sleep(1); // una persona real hace pausas entre clics
}
