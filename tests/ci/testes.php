<?php
// SOMENTE PARA TESTES AUTOMÁTICOS (GitHub Actions): testa pelo navegador "de mentira" (HTTP) o que a v16 mudou.
// Uso: php tests/ci/testes.php http://127.0.0.1:8080 <pasta-do-site> <pasta-de-saida>
[$_, $BASE, $SITE, $SAIDA] = $argv;
$pdo = new PDO('mysql:host=127.0.0.1;dbname=gestao_teste;charset=utf8mb4', 'root', 'root', [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
$ok = 0; $falhas = [];
function checa($cond, $nome) { global $ok, $falhas; if ($cond) { $ok++; echo "  ✔ $nome\n"; } else { $falhas[] = $nome; echo "  ✘ $nome\n"; } }
function um($sql, $p = []) { global $pdo; $s = $pdo->prepare($sql); $s->execute($p); return $s->fetch(); }
function val($sql, $p = []) { global $pdo; $s = $pdo->prepare($sql); $s->execute($p); return $s->fetchColumn(); }

class Nav {
    public $jar, $ultimo = '', $url = '';
    function __construct() { $this->jar = tempnam(sys_get_temp_dir(), 'ck'); }
    function req($path, $post = null) {
        global $BASE;
        $c = curl_init($BASE . '/' . ltrim($path, '/'));
        curl_setopt_array($c, [CURLOPT_RETURNTRANSFER => true, CURLOPT_FOLLOWLOCATION => true, CURLOPT_COOKIEJAR => $this->jar, CURLOPT_COOKIEFILE => $this->jar]);
        if ($post !== null) { curl_setopt($c, CURLOPT_POST, true); curl_setopt($c, CURLOPT_POSTFIELDS, $post); }
        $this->ultimo = (string)curl_exec($c); $this->url = curl_getinfo($c, CURLINFO_EFFECTIVE_URL); $code = curl_getinfo($c, CURLINFO_HTTP_CODE); curl_close($c);
        return $code;
    }
    function csrf($path = 'painel.php') { $this->req($path); preg_match('/name="csrf" value="([^"]+)"/', $this->ultimo, $m); return $m[1] ?? ''; }
    function login($email) { $t = $this->csrf('index.php'); $this->req('index.php', ['csrf' => $t, 'email' => $email, 'senha' => 'senha12345']); return strpos($this->url, 'index.php') === false; }
    function post($path, $dados, $pagina = null) { $dados['csrf'] = $this->csrf($pagina ?? $path); return $this->req($path, $dados); }
    function aviso() { return preg_match('/class="aviso[^"]*"[^>]*>(.*?)<\/div>/s', $this->ultimo, $m) ? trim(strip_tags($m[1])) : ''; }
}
function salvar($nome, $html) { global $SAIDA; file_put_contents("$SAIDA/$nome.html", $html); }

// ---------- Usuários ----------
$h = password_hash('senha12345', PASSWORD_DEFAULT);
foreach ([['Ana Admin', 'adm@t.com', 'admin'], ['Carlos Cadastro', 'cad@t.com', 'cadastrador'], ['Fernanda Financeiro', 'fin@t.com', 'financeiro'],
          ['Gil Enoturismo', 'eno@t.com', 'gerente_enoturismo'], ['Paula Consulta', 'con@t.com', 'consulta_tour']] as [$n, $e, $p])
    $pdo->prepare("INSERT INTO usuarios (nome, email, senha_hash, perfil, status) VALUES (?,?,?,?, 'ativo')")->execute([$n, $e, $h, $p]);
$pdo->exec("INSERT INTO guias (nome, funcao) VALUES ('Guia Teste', 'guia')");
$hoje = date('Y-m-d'); $mes = date('Y-m'); $amanha = date('Y-m-d', strtotime('+1 day'));

$adm = new Nav(); checa($adm->login('adm@t.com'), 'login do administrador');

echo "\n[1] Backfill da migração: estorno antigo 'realizado' vira estorno total\n";
$leg = um("SELECT valor_pago, valor_estornado, qtd, qtd_cancelada FROM tour_vendas WHERE comentario = 'legado realizado'");
checa($leg && (float)$leg['valor_estornado'] === (float)$leg['valor_pago'] && (int)$leg['qtd_cancelada'] === (int)$leg['qtd'], 'valor estornado = valor pago e todos cancelados');

echo "\n[2] Tour novo exige dados da NFS-e\n";
$antes = (int)val('SELECT COUNT(*) FROM tour_vendas');
$adm->post("tours.php?mes=$mes", ['id' => 0, 'data_tour' => $hoje, 'horario' => '10:00', 'cliente_id' => 0, 'f_tipo' => 'PF', 'f_nome' => 'Joao', 'f_doc' => '', 'f_cep' => '', 'f_numero' => '', 'qtd' => 2, 'valor_pago' => '200,00', 'modalidade' => 'pix']);
checa((int)val('SELECT COUNT(*) FROM tour_vendas') === $antes, 'sem nome completo/CPF/CEP/número: não salva');
checa(stripos($adm->aviso(), 'nome completo') !== false, 'mensagem pede o nome completo');
checa(strpos($adm->ultimo, 'value="Joao"') !== false, 'o que foi digitado volta para o formulário');
$adm->post("tours.php?mes=$mes", ['id' => 0, 'data_tour' => $hoje, 'horario' => '10:00', 'cliente_id' => 0, 'f_tipo' => 'PF', 'f_nome' => 'João da Silva', 'f_doc' => '111.111.111-11', 'f_cep' => '70000-000', 'f_numero' => '10', 'qtd' => 2, 'valor_pago' => '200,00', 'modalidade' => 'pix']);
checa(stripos($adm->aviso(), 'CPF válido') !== false, 'CPF inválido é recusado');
$adm->post("tours.php?mes=$mes", ['id' => 0, 'data_tour' => $hoje, 'horario' => '10:00', 'cliente_id' => 0, 'f_tipo' => 'PF', 'f_nome' => 'João da Silva', 'f_doc' => '529.982.247-25', 'f_cep' => '70040-010', 'f_numero' => '120', 'f_complemento' => 'apto 3', 'f_endereco' => 'SQS 105', 'f_bairro' => 'Asa Sul', 'f_cidade' => 'Brasília', 'f_uf' => 'DF', 'novo_telefone' => '(61) 99999-1111', 'novo_email' => 'joao@exemplo.com.br', 'qtd' => 5, 'valor_pago' => '500,00', 'modalidade' => 'pix', 'recebido' => 'on']);
$cli = um("SELECT * FROM clientes WHERE nome = 'João da Silva'");
checa($cli && $cli['cpf'] === '529.982.247-25' && $cli['cep'] === '70040-010' && $cli['numero'] === '120' && $cli['complemento'] === 'apto 3' && $cli['uf'] === 'DF', 'cliente novo criado com CPF, CEP, número e complemento');
$t1 = um('SELECT * FROM tour_vendas WHERE cliente_id = ?', [$cli['id'] ?? 0]);
checa((bool)$t1, 'tour salvo');
$adm->post("tours.php?mes=$mes", ['id' => 0, 'data_tour' => $hoje, 'horario' => '11:00', 'cliente_id' => 0, 'f_tipo' => 'PF', 'f_nome' => 'Outro Nome', 'f_doc' => '52998224725', 'f_cep' => '70040010', 'f_numero' => '1', 'qtd' => 1, 'valor_pago' => '100']);
checa(stripos($adm->aviso(), 'já está no cadastro') !== false, 'CPF repetido manda escolher o cliente existente');
$adm->post("tours.php?mes=$mes", ['id' => 0, 'data_tour' => $hoje, 'horario' => '11:00', 'cliente_id' => 0, 'f_tipo' => 'PJ', 'f_nome' => 'Empresa Exemplo Ltda', 'f_doc' => '11.222.333/0001-81', 'f_cep' => '70000-000', 'f_numero' => 'S/N', 'qtd' => 3, 'valor_pago' => '300', 'modalidade' => 'link']);
checa((bool)um("SELECT id FROM clientes WHERE cnpj = '11.222.333/0001-81' AND tipo_pessoa = 'PJ'"), 'cliente PJ com CNPJ e número S/N');

echo "\n[3] Estorno parcial e totais líquidos\n";
$base = ['id' => $t1['id'], 'data_tour' => $hoje, 'horario' => '10:00', 'cliente_id' => $cli['id'], 'f_tipo' => 'PF', 'f_nome' => 'João da Silva', 'f_doc' => '529.982.247-25', 'f_cep' => '70040-010', 'f_numero' => '120', 'qtd' => 5, 'valor_pago' => '500,00', 'modalidade' => 'pix', 'recebido' => 'on'];
$adm->post("tours.php?mes=$mes", $base + ['estorno' => 'realizado', 'valor_estornado' => '600,00', 'qtd_cancelada' => 1]);
checa(stripos($adm->aviso(), 'não pode ser maior') !== false, 'estorno maior que o pago é recusado');
$adm->post("tours.php?mes=$mes", $base + ['estorno' => 'realizado', 'valor_estornado' => '120,00', 'qtd_cancelada' => 1, 'estorno_data' => $hoje]);
$t1 = um('SELECT * FROM tour_vendas WHERE id = ?', [$t1['id']]);
checa($t1['estorno'] === 'realizado' && (float)$t1['valor_estornado'] === 120.0 && (int)$t1['qtd_cancelada'] === 1, 'estorno parcial gravado (R$ 120, 1 pessoa)');
$adm->req("tours.php?mes=$mes"); salvar('tours', $adm->ultimo);
checa(strpos($adm->ultimo, 'Estorno parcial de R$ 120,00') !== false, 'lista mostra "Estorno parcial de R$ 120,00"');
checa(strpos($adm->ultimo, 'R$ 380,00') !== false, 'lista mostra o valor líquido R$ 380,00');
// Vendido do mês = 380 (tour parcial) + 300 (PJ); o legado é de outro mês.
checa(preg_match('/<span>Vendido<\/span><strong>R\$ 680,00/', $adm->ultimo) === 1, 'card Vendido já desconta o estorno (R$ 680,00)');
checa(preg_match('/<span>Estornado<\/span><strong>R\$ 120,00/', $adm->ultimo) === 1, 'card Estornado mostra R$ 120,00');
checa(preg_match('/<span>Pessoas<\/span><strong>7</', $adm->ultimo) === 1, 'pessoas líquidas: 4 + 3 = 7');
$adm->req("relatorio.php?mes=$mes"); salvar('relatorio', $adm->ultimo);
checa(strpos($adm->ultimo, 'R$ 680,00') !== false, 'relatório mensal com total líquido');
$adm->req("tours.php?mes=$mes&exportar=1");
checa(strpos($adm->ultimo, 'Valor líquido') !== false && strpos($adm->ultimo, '380,00') !== false && strpos($adm->ultimo, '70040-010') !== false, 'CSV com valor líquido e dados da NFS-e');

echo "\n[4] Tour antigo sem dados fiscais continua editável\n";
$pdo->exec("INSERT INTO clientes (nome) VALUES ('Maria')");
$mid = (int)$pdo->lastInsertId();
$pdo->prepare("INSERT INTO tour_vendas (cliente_id, data_tour, horario, qtd, valor_pago) VALUES (?,?,?,?,?)")->execute([$mid, $hoje, '15:00:00', 2, 160]);
$tid = (int)$pdo->lastInsertId();
$adm->post("tours.php?mes=$mes", ['id' => $tid, 'data_tour' => $hoje, 'horario' => '15:00', 'cliente_id' => $mid, 'f_tipo' => 'PF', 'f_nome' => 'Maria', 'f_doc' => '', 'f_cep' => '', 'f_numero' => '', 'qtd' => 2, 'valor_pago' => '160', 'estorno' => 'solicitado']);
checa(val('SELECT estorno FROM tour_vendas WHERE id = ?', [$tid]) === 'solicitado', 'salvou o estorno solicitado sem exigir CPF de um tour antigo');
checa(strpos($adm->ultimo, 'faltam dados NFS-e') !== false, 'lista avisa "faltam dados NFS-e"');

echo "\n[5] Eventos\n";
$eno = new Nav(); checa($eno->login('eno@t.com'), 'login do gerente de enoturismo');
$eno->post("eventos.php?mes=$mes", ['acao' => 'evento_salvar', 'evento_id' => 0, 'nome' => 'Jantar harmonizado', 'data_evento' => $amanha, 'horario' => '20:00', 'capacidade' => 6, 'preco' => '150,00'], "eventos.php?mes=$mes");
$ev = um("SELECT * FROM eventos WHERE nome = 'Jantar harmonizado'");
checa($ev && (int)$ev['capacidade'] === 6 && (float)$ev['preco'] === 150.0, 'gerente de enoturismo cadastra evento');
$eno->post("eventos.php?mes=$mes", ['id' => 0, 'evento_id' => $ev['id'], 'cliente_id' => $cli['id'], 'f_tipo' => 'PF', 'f_nome' => 'João da Silva', 'f_doc' => '529.982.247-25', 'f_cep' => '70040-010', 'f_numero' => '120', 'qtd' => 4, 'valor_pago' => '', 'modalidade' => 'pix'], "eventos.php?mes=$mes");
$s1 = um('SELECT * FROM evento_vendas WHERE evento_id = ? ORDER BY id LIMIT 1', [$ev['id']]);
checa($s1 && (float)$s1['valor_pago'] === 600.0, 'venda sem valor usa preço × pessoas (R$ 600)');
$eno->post("eventos.php?mes=$mes", ['id' => 0, 'evento_id' => $ev['id'], 'cliente_id' => 0, 'f_tipo' => 'PF', 'f_nome' => 'Beatriz Souza', 'f_doc' => '168.995.350-09', 'f_cep' => '71000-000', 'f_numero' => '5', 'qtd' => 3, 'valor_pago' => '450', 'modalidade' => 'link'], "eventos.php?mes=$mes");
checa(stripos($eno->aviso(), 'passou da lotação') !== false, 'aviso ao passar da lotação (7 de 6)');
$sem = $eno->post("eventos.php?mes=$mes", ['id' => 0, 'evento_id' => $ev['id'], 'cliente_id' => 0, 'f_tipo' => 'PF', 'f_nome' => 'Sem Documento', 'f_doc' => '', 'f_cep' => '', 'f_numero' => '', 'qtd' => 1], "eventos.php?mes=$mes");
checa(stripos($eno->aviso(), 'CPF') !== false || stripos($eno->aviso(), 'nome') !== false, 'venda de evento também exige dados da NFS-e');
$eno->post("eventos.php?mes=$mes", ['id' => $s1['id'], 'evento_id' => $ev['id'], 'cliente_id' => $cli['id'], 'f_tipo' => 'PF', 'f_nome' => 'João da Silva', 'f_doc' => '529.982.247-25', 'f_cep' => '70040-010', 'f_numero' => '120', 'qtd' => 4, 'valor_pago' => '600,00', 'modalidade' => 'pix', 'estorno' => 'realizado', 'valor_estornado' => '150', 'qtd_cancelada' => 1], "eventos.php?mes=$mes");
$eno->req("eventos.php?mes=$mes"); salvar('eventos', $eno->ultimo);
checa(strpos($eno->ultimo, 'Estorno parcial de R$ 150,00') !== false, 'estorno parcial em evento');
checa(preg_match('/<span>Vendido<\/span><strong>R\$ 900,00/', $eno->ultimo) === 1, 'vendido do mês em eventos = 450 + 600 − 150 = R$ 900,00');
checa(strpos($eno->ultimo, '6 de 6 lugares') !== false, 'ocupação líquida 6 de 6 depois do cancelamento');
$eno->post("eventos.php?mes=$mes", ['id' => $s1['id'], 'acao' => 'presente'], "eventos.php?mes=$mes");
checa(val('SELECT presenca FROM evento_vendas WHERE id = ?', [$s1['id']]) === 'presente', 'presença confirmada no evento');
$eno->req("eventos.php?mes=$mes&exportar=1");
checa(strpos($eno->ultimo, 'Jantar harmonizado') !== false && strpos($eno->ultimo, '450,00') !== false, 'CSV de eventos');
$con = new Nav(); $con->login('con@t.com');
$con->req("eventos.php?mes=$mes");
checa(strpos($con->ultimo, 'Jantar harmonizado') !== false && strpos($con->ultimo, 'Registrar venda de evento') === false, 'perfil consulta vê eventos, sem lançar');
$antesEv = (int)val('SELECT COUNT(*) FROM eventos');
$con->post("eventos.php?mes=$mes", ['acao' => 'evento_salvar', 'evento_id' => 0, 'nome' => 'Invasor', 'data_evento' => $amanha, 'horario' => '10:00'], "eventos.php?mes=$mes");
checa((int)val('SELECT COUNT(*) FROM eventos') === $antesEv, 'perfil consulta não cadastra evento');

echo "\n[6] NFS-e\n";
$adm->post("tours.php?mes=$mes", ['id' => $t1['id'], 'acao' => 'presente']);
$fin = new Nav(); checa($fin->login('fin@t.com'), 'login do financeiro');
$fin->req("nfse.php?mes=$mes"); salvar('nfse', $fin->ultimo);
checa(strpos($fin->ultimo, 'João da Silva') !== false && strpos($fin->ultimo, 'R$ 380,00') !== false && strpos($fin->ultimo, 'R$ 450,00') !== false, 'lista os presentes de tour (R$ 380) e evento (R$ 450) com valor líquido');
checa(strpos($fin->ultimo, 'Beatriz') === false, 'quem não teve presença confirmada não aparece');
$fin->post("nfse.php?mes=$mes", ['id' => $t1['id'], 'tipo_venda' => 'tour', 'acao' => 'emitida', 'numero' => ''], "nfse.php?mes=$mes");
checa(stripos($fin->aviso(), 'número') !== false, 'emitida exige o número');
$fin->post("nfse.php?mes=$mes", ['id' => $t1['id'], 'tipo_venda' => 'tour', 'acao' => 'emitida', 'numero' => '2026/123'], "nfse.php?mes=$mes");
checa(um('SELECT nfse_status, nfse_numero FROM tour_vendas WHERE id = ?', [$t1['id']]) == ['nfse_status' => 'emitida', 'nfse_numero' => '2026/123'], 'NFS-e nº 2026/123 registrada');
$fin->req("nfse.php?mes=$mes&ver=pendente&exportar=1");
checa(strpos($fin->ultimo, 'Ingresso para o evento Jantar harmonizado') !== false && strpos($fin->ultimo, '529.982.247-25') !== false, 'CSV de NFS-e com descrição e CPF');
checa(strpos($fin->ultimo, '2026/123') === false, 'a emitida saiu da lista "a emitir"');
$con->req('nfse.php'); checa(strpos($con->ultimo, 'NFS-e de tours e eventos') === false, 'perfil consulta não vê NFS-e');

echo "\n[7] Alertas (IA) e páginas sem avisos do PHP\n";
$out = shell_exec('cd ' . escapeshellarg($SITE) . ' && php cron_ia.php alertas 2>&1');
checa(strpos($out, 'com erros') === false, 'regras de alerta rodam sem erro: ' . trim($out));
checa((bool)val("SELECT COUNT(*) FROM ia_cartoes WHERE tipo = 'evento_amanha'"), 'cartão "confirmar o evento de amanhã" criado');
foreach (['painel.php', "tours.php?mes=$mes", "relatorio.php?mes=$mes", "eventos.php?mes=$mes", "nfse.php?mes=$mes&ver=todas", 'clientes.php', "clientes.php?editar={$cli['id']}", 'crm_painel.php', 'ia.php', 'ia_config.php', "tours.php?mes=$mes&editar={$t1['id']}", "eventos.php?mes=$mes&editar={$s1['id']}", "eventos.php?mes=$mes&evento={$ev['id']}", 'auditoria.php'] as $pg) {
    $code = $adm->req($pg);
    checa($code === 200 && stripos($adm->ultimo, 'Fatal error') === false && stripos($adm->ultimo, 'Warning</b>') === false, "abre $pg");
    salvar('pg_' . preg_replace('/\W+/', '_', $pg), $adm->ultimo);
}
$adm->req('clientes_busca.php?q=Jo');
$j = json_decode($adm->ultimo, true);
checa(isset($j[0]['numero']) && $j[0]['cep'] === '70040-010', 'busca de clientes devolve os dados da NFS-e');

echo "\nResultado: $ok ok, " . count($falhas) . " falha(s)\n";
if ($falhas) { echo "Falhas:\n - " . implode("\n - ", $falhas) . "\n"; exit(1); }
