# SOMENTE PARA TESTES AUTOMÁTICOS: capturas de tela das telas novas (computador e celular).
import sys
from playwright.sync_api import sync_playwright
B, OUT, MES = sys.argv[1], sys.argv[2], sys.argv[3]
def entrar(pg, email):
    pg.goto(B + '/index.php'); pg.fill('input[name=email]', email); pg.fill('input[name=senha]', 'senha12345'); pg.click('button[type=submit]'); pg.wait_for_load_state()
with sync_playwright() as p:
    b = p.chromium.launch()
    pg = b.new_page(viewport={'width': 1366, 'height': 900}); entrar(pg, 'adm@t.com')
    pg.goto(f'{B}/tours.php?mes={MES}'); pg.screenshot(path=f'{OUT}/01_tours_lista.png', full_page=True)
    pg.goto(f'{B}/tours.php?mes={MES}'); pg.click('summary'); pg.wait_for_timeout(300)
    pg.locator('details.cartao').first.screenshot(path=f'{OUT}/02_tours_form_novo.png')
    pg.goto(f'{B}/tours.php?mes={MES}&editar=2'); pg.select_option('#f-estorno', 'realizado'); pg.wait_for_timeout(200)
    pg.locator('details.cartao').first.screenshot(path=f'{OUT}/03_tours_form_estorno.png')
    pg.goto(f'{B}/eventos.php?mes={MES}'); pg.screenshot(path=f'{OUT}/04_eventos.png', full_page=True)
    pg.goto(f'{B}/eventos.php?mes={MES}&nova_venda=1&ev=1'); pg.locator('#venda').screenshot(path=f'{OUT}/05_evento_venda.png')
    pg.goto(f'{B}/nfse.php?mes={MES}&ver=todas'); pg.screenshot(path=f'{OUT}/06_nfse.png', full_page=True)
    pg.goto(f'{B}/ia.php'); pg.screenshot(path=f'{OUT}/07_ia.png', full_page=False)
    m = b.new_page(viewport={'width': 390, 'height': 844}); entrar(m, 'adm@t.com')
    m.goto(f'{B}/eventos.php?mes={MES}&nova_venda=1&ev=1'); m.screenshot(path=f'{OUT}/08_celular_venda_evento.png', full_page=True)
    m.goto(f'{B}/nfse.php?mes={MES}&ver=todas'); m.screenshot(path=f'{OUT}/09_celular_nfse.png', full_page=True)
    b.close()
