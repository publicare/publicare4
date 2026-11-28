#!/usr/bin/env node
/*
 * Tira as capturas de tela do manual (docs/usuario/capturas.json) numa instalação de DEMONSTRAÇÃO e grava uma <id>.png por captura.
 * O resultado entra no manual por `bin/pbl manual-gerar --capturas=<pasta>`. Não há PNG no repositório (ADR 0043).
 *
 * Uso: node manual/capturas-executar.mjs --base=http://previa:8080 --saida=<pasta> [--chromium=/usr/bin/chromium] [--puppeteer=<módulo>]
 *
 * Só funciona com contas FICTÍCIAS: entra com os logins de demonstração (admin, editor, autor) e a senha de demonstração do PBL4,
 * que o pacote da prévia (previa/gerar-pacote.php) cria. Nunca aponte para uma instalação real: a senha de demonstração não existe lá
 * e o script recusa endereços que não sejam http://previa:8080, localhost ou 127.0.0.1 (a menos que se passe --aceito-fora-da-previa).
 * Precisa de Node 20+, do puppeteer-core e de um Chromium; sem dependências do repositório.
 */
import { readFileSync, mkdirSync, writeFileSync } from 'node:fs';
import { dirname, join } from 'node:path';
import { fileURLToPath } from 'node:url';

const args = Object.fromEntries(process.argv.slice(2).map((a) => {
  const m = a.match(/^--([^=]+)(?:=(.*))?$/);
  return m ? [m[1], m[2] ?? true] : [a, true];
}));
const base = String(args.base ?? '').replace(/\/$/, '');
const saida = String(args.saida ?? '');
if (!base || !saida) {
  console.error('Uso: node manual/capturas-executar.mjs --base=http://previa:8080 --saida=<pasta>');
  process.exit(2);
}
const host = new URL(base).hostname;
if (!['previa', 'localhost', '127.0.0.1'].includes(host) && !args['aceito-fora-da-previa']) {
  console.error(`Recusado: ${host} não parece uma instalação de demonstração. Use previa, localhost ou 127.0.0.1.`);
  process.exit(2);
}
const SENHA_DEMO = 'demo-2026-pbl4';
const raiz = join(dirname(fileURLToPath(import.meta.url)), '..');
const capturas = JSON.parse(readFileSync(join(raiz, 'docs/usuario/capturas.json'), 'utf8')).capturas;
const { default: puppeteer } = await import(String(args.puppeteer ?? 'puppeteer-core'));
mkdirSync(saida, { recursive: true });

const navegador = await puppeteer.launch({ executablePath: String(args.chromium ?? '/usr/bin/chromium'), args: ['--no-sandbox', '--headless=new'] });
const falhas = [];
const feitas = [];
try {
  for (const papel of ['admin', 'editor', 'autor']) {
    const doPapel = capturas.filter((c) => c.papel === papel);
    if (doPapel.length === 0) {
      continue;
    }
    const contexto = await navegador.createBrowserContext();
    const pagina = await contexto.newPage();
    await pagina.emulateMediaFeatures([{ name: 'prefers-color-scheme', value: 'light' }]);
    await pagina.setViewport({ width: 1280, height: 800, deviceScaleFactor: 1 });
    await pagina.goto(`${base}/_pbl/entrar`, { waitUntil: 'networkidle0' });
    await pagina.type('input[name="login"]', papel);
    await pagina.type('input[name="senha"]', SENHA_DEMO);
    await Promise.all([pagina.waitForNavigation({ waitUntil: 'networkidle0' }), pagina.click('form button[type="submit"]')]);
    if (pagina.url().includes('/entrar')) {
      falhas.push(`${papel}: não consegui entrar (conta ou senha de demonstração ausentes?)`);
      await contexto.close();
      continue;
    }
    for (const c of doPapel) {
      try {
        await pagina.setViewport({ width: c.largura ?? 1280, height: 860, deviceScaleFactor: 1 });
        const resposta = await pagina.goto(base + c.pagina_do_painel, { waitUntil: 'networkidle0' });
        if (!resposta || resposta.status() >= 400) {
          throw new Error(`HTTP ${resposta ? resposta.status() : '?'}`);
        }
        // A área visível, como numa tela de verdade (o menu lateral fica inteiro), e não a página rolável toda.
        await pagina.screenshot({ path: join(saida, `${c.id}.png`) });
        feitas.push(c.id);
      } catch (e) {
        falhas.push(`${c.id}: ${e.message}`);
      }
    }
    await contexto.close();
  }
} finally {
  await navegador.close();
}
writeFileSync(join(saida, 'LEIAME.txt'), `Capturas do manual (instalação de demonstração). ${feitas.length} feitas, ${falhas.length} falhas.\n`);
console.log(`Capturas feitas: ${feitas.length} de ${capturas.length}`);
if (falhas.length > 0) {
  console.error('Falhas:\n- ' + falhas.join('\n- '));
  process.exit(1);
}
