// Convoca E2E — Playwright Test
// Ejecuta contra la demo. Los formularios públicos no requieren login.
// Para flujos admin (pagos, panel) se puede añadir autenticación vía cookie.

const { test, expect } = require('@playwright/test');

const BASE = process.env.E2E_BASE || 'https://demo.getconvoca.app';

test.describe('Convoca E2E — funcionalidades públicas', () => {

  test('Home carga y renderiza el theme', async ({ page }) => {
    const resp = await page.goto(BASE + '/', { waitUntil: 'networkidle' });
    expect(resp.status()).toBe(200);
    await expect(page).toHaveTitle(/Convoca Demo/);
  });

  test('Página de actividades lista actividades o declara que no hay', async ({ page }) => {
    const resp = await page.goto(BASE + '/actividades/', { waitUntil: 'networkidle' });
    expect(resp.status()).toBe(200);
    // El archivo debe pintar la consulta de actividades: tarjetas o, si no hay publicadas,
    // el bloque explícito de «sin resultados». Un titular cualquiera no basta (#78).
    const consulta = page.locator('.wp-block-query');
    await expect(consulta).toHaveCount(1);
    const tarjetas = consulta.locator('.convoca-card, article.convoca-actividad, .wp-block-post-template > li');
    const sinResultados = consulta.locator('.wp-block-query-no-results');
    const total = await tarjetas.count();
    if (total > 0) {
      await expect(tarjetas.first()).toBeVisible();
    } else {
      await expect(sinResultados).toHaveCount(1);
      await expect(sinResultados).toContainText(/no se ha publicado nada|No content has been published/i);
    }
  });

  test('Página de alta de socio renderiza el formulario', async ({ page }) => {
    const resp = await page.goto(BASE + '/alta-socios/', { waitUntil: 'networkidle' });
    expect(resp.status()).toBe(200);
    // El formulario de alta debe tener al menos un input
    const inputs = await page.locator('input, select, textarea').count();
    expect(inputs).toBeGreaterThan(0);
  });

  test('Página de voluntariado renderiza el formulario', async ({ page }) => {
    const resp = await page.goto(BASE + '/voluntariado/', { waitUntil: 'networkidle' });
    expect(resp.status()).toBe(200);
    const inputs = await page.locator('input, select, textarea').count();
    expect(inputs).toBeGreaterThan(0);
  });

  test('Página de renovar renderiza el shortcode', async ({ page }) => {
    const resp = await page.goto(BASE + '/renovar/', { waitUntil: 'networkidle' });
    expect(resp.status()).toBe(200);
    // Debe existir algo (formulario de renovación o mensaje)
    const content = await page.textContent('body');
    expect(content.length).toBeGreaterThan(100);
  });

  test('Página de pago-ok carga', async ({ page }) => {
    const resp = await page.goto(BASE + '/pago-ok/', { waitUntil: 'networkidle' });
    expect(resp.status()).toBe(200);
  });

  test('Página de pago-ko carga', async ({ page }) => {
    const resp = await page.goto(BASE + '/pago-ko/', { waitUntil: 'networkidle' });
    expect(resp.status()).toBe(200);
  });

  test('Widget del asistente presente en el DOM', async ({ page }) => {
    await page.goto(BASE + '/', { waitUntil: 'networkidle' });
    // El widget del asistente: buscamos el contenedor o el botón flotante
    const widget = await page.locator('[class*="assistant"], [class*="convoca-assistant"], [data-assistant], iframe').count();
    expect(widget).toBeGreaterThan(0);
  });

  test('Dark mode toggle funciona', async ({ page }) => {
    await page.goto(BASE + '/', { waitUntil: 'networkidle' });
    const toggle = page.locator('.dark-mode-toggle').first();
    await expect(toggle).toHaveCount(1);
    const estado = () => page.evaluate(() => ({
      clase: document.documentElement.classList.contains('dark-mode'),
      pressed: document.querySelector('.dark-mode-toggle').getAttribute('aria-pressed'),
    }));
    const antes = await estado();
    await toggle.click({ timeout: 5000, force: true });
    const despues = await estado();
    // Lo que cambia de verdad: la clase `dark-mode` en <html> y `aria-pressed` (#78).
    expect(despues.clase).toBe(!antes.clase);
    expect(despues.pressed).not.toBe(antes.pressed);
    expect(despues.pressed).toBe(String(despues.clase));
  });

  test('REST API pública responde', async ({ request }) => {
    const r = await request.get(BASE + '/wp-json/convoca-enroll/v1/actividades');
    expect(r.status()).toBe(200);
    const body = await r.json();
    expect(Array.isArray(body)).toBe(true);
  });

  test('Assistant REST responde', async ({ request }) => {
    const r = await request.post(BASE + '/wp-json/convoca/v1/assistant/search', {
      data: { query: 'voluntariado' },
      headers: { 'Content-Type': 'application/json' },
    });
    expect(r.status()).toBe(200);
    const body = await r.json();
    expect(body.results).toBeDefined();
  });
});
