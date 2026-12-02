<?php
// Eventos: cadastro dos eventos (nome, data, horário, lugares, preço) e as vendas de cada um, na mesma dinâmica dos tours
// (cliente com dados da NFS-e, pagamento, comprovante, presença, estorno total ou parcial).
require __DIR__ . '/inc/app.php';
exigir_login();
if (!pode_ver_eventos()) negar();
$pdo = db();
if (!exp_v16()) {
    $titulo = 'Eventos';
    require __DIR__ . '/inc/topo.php';
    echo '<div class="aviso erro">' . (eh_admin() ? 'Esta tela precisa da migração do banco: rode no phpMyAdmin o arquivo migracao_v16.sql (só acrescenta campos e tabelas).' : 'A tela está em instalação. Tente novamente mais tarde.') . '</div>';
    require __DIR__ . '/inc/rodape.php';
    exit;
}
$mes = preg_match('/^\d{4}-\d{2}$/', $_GET['mes'] ?? '') ? $_GET['mes'] : date('Y-m');
$ini = $mes . '-01';
$fim = date('Y-m-t', strtotime($ini));
$quem = $GLOBALS['USUARIO']['nome'];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check();
    $acao = $_POST['acao'] ?? 'salvar';
    $volta = 'eventos.php?mes=' . $mes;

    // ----- Cadastro do evento -----
    if ($acao === 'evento_salvar' || $acao === 'evento_excluir') {
        if (!pode_editar_eventos()) negar();
        $eid = (int)($_POST['evento_id'] ?? 0);
        $antes = $eid ? linha('eventos', $eid) : null;
        if ($eid && !$antes) { flash('Evento não encontrado.', 'erro'); ir($volta); }
        if ($acao === 'evento_excluir') {
            exigir_admin();
            $s = $pdo->prepare('SELECT COUNT(*) FROM evento_vendas WHERE evento_id = ?'); $s->execute([$eid]);
            if ($s->fetchColumn()) { flash('Não é possível excluir: o evento tem vendas. Desative-o se não for mais acontecer.', 'erro'); ir($volta); }
            $pdo->prepare('DELETE FROM eventos WHERE id = ?')->execute([$eid]);
            registrar_log('evento', $eid, 'Evento excluído', $antes['nome'] . ' · ' . data_br($antes['data_evento']));
            flash('Evento excluído.'); ir($volta);
        }
        $nome = mb_substr(texto_limpo($_POST['nome'] ?? ''), 0, 120);
        $data = $_POST['data_evento'] ?? ''; $hora = $_POST['horario'] ?? '';
        if ($nome === '' || !preg_match('/^\d{4}-\d{2}-\d{2}$/', $data) || !preg_match('/^\d{2}:\d{2}/', $hora)) { flash('Informe nome, data e horário do evento.', 'erro'); ir($volta . ($eid ? '&evento=' . $eid : '&novo_evento=1')); }
        $cap = trim((string)($_POST['capacidade'] ?? '')) === '' ? null : max(1, (int)$_POST['capacidade']);
        $preco = trim((string)($_POST['preco'] ?? '')) === '' ? null : parse_valor($_POST['preco']);
        $d = ['nome' => $nome, 'data_evento' => $data, 'horario' => $hora, 'capacidade' => $cap, 'preco' => $preco,
              'descricao' => vazio_null(mb_substr(texto_limpo($_POST['descricao'] ?? ''), 0, 500)), 'ativo' => isset($_POST['ativo']) || !$eid ? 1 : 0];
        if ($eid) {
            $pdo->prepare('UPDATE eventos SET ' . implode(' = ?, ', array_keys($d)) . ' = ? WHERE id = ?')->execute(array_merge(array_values($d), [$eid]));
            registrar_alteracao('evento', 'eventos', $eid, $antes, 'Evento alterado');
        } else {
            $d['criado_por'] = (int)$GLOBALS['USUARIO']['id'];
            $pdo->prepare('INSERT INTO eventos (' . implode(', ', array_keys($d)) . ') VALUES (' . implode(',', array_fill(0, count($d), '?')) . ')')->execute(array_values($d));
            $eid = (int)$pdo->lastInsertId();
            registrar_log('evento', $eid, 'Evento cadastrado', $nome . ' · ' . data_br($data) . ' ' . substr($hora, 0, 5) . ($cap ? ' · ' . $cap . ' lugares' : '') . ($preco !== null ? ' · ' . brl($preco) . ' por pessoa' : ''));
        }
        flash('Evento salvo.'); ir('eventos.php?mes=' . substr($data, 0, 7) . '#ev-' . $eid);
    }

    // ----- Vendas -----
    $id = (int)($_POST['id'] ?? 0);
    $reg = $id ? linha('evento_vendas', $id) : null;
    if ($id && !$reg) { flash('Registro não encontrado.', 'erro'); ir($volta); }
    $log = fn($op, $det = '') => registrar_log('evento_venda', $id, $op, $det);
    if ($acao === 'excluir') {
        exigir_admin();
        apagar_comprovante($reg['comprovante']);
        $pdo->prepare('DELETE FROM evento_vendas WHERE id = ?')->execute([$id]);
        $log('Venda excluída', valor_legivel('cliente_id', $reg['cliente_id']) . ' · ' . brl($reg['valor_pago']));
        flash('Registro excluído.'); ir($volta);
    }
    if (!pode_editar_eventos()) negar();
    if ($reg && !pode_alterar_evento_venda($reg)) { flash('Presença já registrada: só o Administrador pode alterar esta venda.', 'erro'); ir($volta); }
    if ($acao === 'receber') {
        $pdo->prepare('UPDATE evento_vendas SET recebido = 1, data_recebimento = COALESCE(data_recebimento, CURDATE()) WHERE id = ?')->execute([$id]);
        registrar_alteracao('evento_venda', 'evento_vendas', $id, $reg, 'Recebimento confirmado');
        flash('Recebimento confirmado.'); ir($volta);
    }
    if ($acao === 'presente' || $acao === 'ausente') {
        $pdo->prepare('UPDATE evento_vendas SET presenca = ?, presenca_em = NOW(), presenca_por = ? WHERE id = ?')->execute([$acao, (int)$GLOBALS['USUARIO']['id'], $id]);
        registrar_alteracao('evento_venda', 'evento_vendas', $id, $reg, 'Presença registrada');
        flash($acao === 'presente' ? 'Presença confirmada.' : 'Ausência registrada.'); ir($volta);
    }
    if ($acao === 'email') {
        if (enviar_email_evento($id)) { $log('E-mail de confirmação enviado'); flash('E-mail de confirmação enviado.'); }
        else flash('Não foi possível enviar o e-mail (cliente sem e-mail válido ou falha no servidor).', 'erro');
        ir($volta);
    }

    $evId = (int)($_POST['evento_id'] ?? 0);
    $ev = $evId ? linha('eventos', $evId) : null;
    $cliente = (int)($_POST['cliente_id'] ?? 0);
    $erroVolta = $volta . ($id ? '&editar=' . $id : '&nova_venda=1');
    $falha = function ($msg) use ($erroVolta) { $_SESSION['form_exp'] = ['tipo' => 'evento', 'post' => $_POST]; flash($msg, 'erro'); ir($erroVolta); };
    if (!$ev) $falha('Escolha o evento.');
    if (!$cliente && trim($_POST['f_nome'] ?? '') === '') $falha('Escolha o cliente na busca ou preencha os dados de um cliente novo.');
    $cliReg = $cliente ? linha('clientes', $cliente) : null;
    $fiscal = null;
    if (!$id || ($reg && (int)$reg['cliente_id'] !== $cliente) || exp_fiscal_mudou($cliReg)) { [$fiscal, $err] = cliente_fiscal_do_post($cliente); if ($err) $falha($err); }
    $qtd = max(1, (int)($_POST['qtd'] ?? 1));
    $txtValor = trim((string)($_POST['valor_pago'] ?? ''));
    $valor = $txtValor === '' && $ev['preco'] !== null ? round((float)$ev['preco'] * $qtd, 2) : parse_valor($txtValor);
    [$est, $err] = exp_estorno_do_post($valor, $qtd);
    if ($err) $falha($err);
    try { $arquivo = salvar_comprovante($_FILES['comprovante'] ?? null); } catch (RuntimeException $ex) { $falha($ex->getMessage()); }
    if ($fiscal) $cliente = cliente_fiscal_gravar($cliente, $fiscal, 'evento');
    $recebido = isset($_POST['recebido']) ? 1 : 0;
    $c = ['evento_id' => $evId, 'cliente_id' => $cliente, 'qtd' => $qtd, 'valor_pago' => $valor,
          'modalidade' => ($_POST['modalidade'] ?? 'pix') === 'link' ? 'link' : 'pix', 'recebido' => $recebido,
          'data_recebimento' => $recebido ? (vazio_null($_POST['data_recebimento'] ?? '') ?: date('Y-m-d')) : null,
          'comentario' => vazio_null(mb_substr((string)($_POST['comentario'] ?? ''), 0, 255))] + $est;
    $msg = 'Venda salva.';
    if ($id) {
        $pdo->prepare('UPDATE evento_vendas SET ' . implode(' = ?, ', array_keys($c)) . ' = ? WHERE id = ?')->execute(array_merge(array_values($c), [$id]));
        $pres = $_POST['presenca'] ?? '';
        if (eh_admin() && in_array($pres, ['pendente', 'presente', 'ausente'], true) && $pres !== $reg['presenca'])
            $pdo->prepare('UPDATE evento_vendas SET presenca = ?, presenca_em = NOW(), presenca_por = ? WHERE id = ?')->execute([$pres, (int)$GLOBALS['USUARIO']['id'], $id]);
    } else {
        $c['criado_por'] = (int)$GLOBALS['USUARIO']['id'];
        $pdo->prepare('INSERT INTO evento_vendas (' . implode(', ', array_keys($c)) . ') VALUES (' . implode(',', array_fill(0, count($c), '?')) . ')')->execute(array_values($c));
        $id = (int)$pdo->lastInsertId();
        registrar_log('evento_venda', $id, 'Inclusão', valor_legivel('evento_id', $evId) . ' · ' . valor_legivel('cliente_id', $cliente) . ' · ' . $qtd . ' pessoa(s) · ' . brl($valor) . ' via ' . valor_legivel('modalidade', $c['modalidade']));
        if (enviar_email_evento($id)) { $msg .= ' E-mail de confirmação enviado ao cliente.'; registrar_log('evento_venda', $id, 'E-mail de confirmação enviado'); }
    }
    if ($arquivo || isset($_POST['remover_comprovante'])) {
        $s = $pdo->prepare('SELECT comprovante FROM evento_vendas WHERE id = ?'); $s->execute([$id]);
        apagar_comprovante($s->fetchColumn());
        $pdo->prepare('UPDATE evento_vendas SET comprovante = ? WHERE id = ?')->execute([$arquivo, $id]);
    }
    if ($reg) registrar_alteracao('evento_venda', 'evento_vendas', $id, $reg);
    // Lotação: avisa se passou dos lugares do evento (não impede: às vezes cabe mais um).
    if ($ev['capacidade'] && ($oc = evento_ocupacao($evId)) > (int)$ev['capacidade']) $msg .= ' Atenção: o evento passou da lotação (' . $oc . ' de ' . (int)$ev['capacidade'] . ' lugares).';
    flash($msg);
    ir('eventos.php?mes=' . substr($ev['data_evento'], 0, 7) . '#ev-' . $evId);
}

// ----- Dados da tela -----
$evMes = $pdo->prepare('SELECT * FROM eventos WHERE data_evento BETWEEN ? AND ? ORDER BY data_evento, horario, nome');
$evMes->execute([$ini, $fim]); $evMes = $evMes->fetchAll();
$st = $pdo->prepare("SELECT v.*, c.nome, c.telefone, c.cpf, c.email, c.tipo_pessoa, c.cnpj, c.cep, c.numero FROM evento_vendas v
    JOIN clientes c ON c.id = v.cliente_id JOIN eventos ev ON ev.id = v.evento_id
    WHERE ev.data_evento BETWEEN ? AND ? ORDER BY ev.data_evento, ev.horario, c.nome");
$st->execute([$ini, $fim]);
$vendas = $st->fetchAll();
$porEvento = [];
foreach ($vendas as $v) $porEvento[(int)$v['evento_id']][] = $v;

if (isset($_GET['exportar'])) {
    $nomes = array_column($evMes, null, 'id');
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="eventos-' . $mes . '.csv"');
    $o = fopen('php://output', 'w');
    fwrite($o, "\xEF\xBB\xBF");
    fputcsv($o, ['Evento', 'Data', 'Horário', 'Cliente', 'CPF', 'CNPJ', 'CEP', 'Número', 'Telefone', 'E-mail', 'Qtd', 'Pessoas canceladas', 'Valor pago', 'Valor estornado', 'Valor líquido', 'Modalidade', 'Recebido', 'Data recebimento', 'Comprovante', 'Presença', 'Estorno', 'NFS-e', 'Comentário'], ';', '"', '');
    foreach ($vendas as $v) {
        $e = $nomes[$v['evento_id']] ?? ['nome' => '', 'data_evento' => '', 'horario' => ''];
        fputcsv($o, [$e['nome'], data_br($e['data_evento']), substr($e['horario'], 0, 5), $v['nome'], $v['cpf'], $v['cnpj'], $v['cep'], $v['numero'], $v['telefone'], $v['email'],
            $v['qtd'], (int)$v['qtd'] - exp_pessoas($v), number_format($v['valor_pago'], 2, ',', ''), number_format(exp_estornado($v), 2, ',', ''), number_format(exp_liquido($v), 2, ',', ''),
            strtoupper($v['modalidade']), $v['recebido'] ? 'Sim' : 'Não', data_br($v['data_recebimento']), $v['comprovante'] ? 'Sim' : 'Não',
            nome_presenca($v['presenca']), exp_estorno_rotulo($v), nome_nfse($v['nfse_status']) . ($v['nfse_numero'] ? ' nº ' . $v['nfse_numero'] : ''), $v['comentario']], ';', '"', '');
    }
    exit;
}

$r = evento_resumo($ini, $fim);
$cont = ['presente' => 0, 'ausente' => 0, 'estorno' => 0];
foreach ($vendas as $v) { if (isset($cont[$v['presenca']])) $cont[$v['presenca']] += exp_pessoas($v); if ($v['estorno'] === 'solicitado') $cont['estorno']++; }

// Formulário de venda
$ed = ['id' => 0, 'evento_id' => (int)($_GET['ev'] ?? 0), 'cliente_id' => 0, 'qtd' => 1, 'valor_pago' => '', 'modalidade' => 'pix', 'recebido' => 0, 'data_recebimento' => '', 'comentario' => '', 'comprovante' => '',
       'presenca' => 'pendente', 'estorno' => 'nenhum', 'valor_estornado' => 0, 'qtd_cancelada' => 0, 'estorno_data' => null];
if (!empty($_GET['editar'])) $ed = linha('evento_vendas', (int)$_GET['editar']) ?: $ed;
[$ed, $cliForm] = exp_form_retomar('evento', $ed);
$podeForm = $ed['id'] ? pode_alterar_evento_venda($ed) : pode_editar_eventos();
$cliAtual = $ed['cliente_id'] ? linha('clientes', $ed['cliente_id']) : null;
$cliFiscal = $cliForm ?: $cliAtual;
// Eventos para escolher: os ativos de 30 dias atrás em diante, mais o da venda em edição.
$sEv = $pdo->prepare('SELECT * FROM eventos WHERE (ativo = 1 AND data_evento >= ?) OR id = ? ORDER BY data_evento, horario');
$sEv->execute([date('Y-m-d', strtotime('-30 days')), (int)$ed['evento_id']]);
$opcoes = $sEv->fetchAll();
// Formulário de evento
$edEv = ['id' => 0, 'nome' => '', 'data_evento' => '', 'horario' => '', 'capacidade' => '', 'preco' => '', 'descricao' => '', 'ativo' => 1];
if (!empty($_GET['evento'])) $edEv = linha('eventos', (int)$_GET['evento']) ?: $edEv;
$abrirVenda = $ed['id'] || isset($_GET['nova_venda']) || $cliForm;
$ant = date('Y-m', strtotime($ini . ' -1 month'));
$prox = date('Y-m', strtotime($ini . ' +1 month'));
$titulo = 'Eventos';
require __DIR__ . '/inc/topo.php';
?>
<div class="filtro">
  <a class="btn sec" href="eventos.php?mes=<?= $ant ?>">‹</a>
  <form method="get"><input type="month" name="mes" value="<?= e($mes) ?>" onchange="this.form.submit()"></form>
  <a class="btn sec" href="eventos.php?mes=<?= $prox ?>">›</a>
  <a class="btn sec" href="eventos.php?mes=<?= e($mes) ?>&exportar=1">Exportar Excel (CSV)</a>
  <?php if (pode_ver_nfse()): ?><a class="btn sec" href="nfse.php?tipo=evento&mes=<?= e($mes) ?>">NFS-e dos eventos</a><?php endif; ?>
</div>

<div class="cards">
  <div class="card"><span>Eventos no mês</span><strong><?= count($evMes) ?></strong></div>
  <div class="card"><span>Pessoas</span><strong><?= (int)$r['pessoas'] ?></strong></div>
  <div class="card"><span>Vendido</span><strong><?= brl($r['total']) ?></strong></div>
  <div class="card"><span>Recebido</span><strong><?= brl($r['recebido']) ?></strong></div>
  <div class="card alerta"><span>A confirmar</span><strong><?= brl($r['pendente']) ?></strong></div>
  <div class="card"><span>Presentes</span><strong><?= $cont['presente'] ?></strong></div>
  <div class="card"><span>Ausentes</span><strong><?= $cont['ausente'] ?></strong></div>
  <div class="card alerta"><span>Estornos solicitados</span><strong><?= $cont['estorno'] ?></strong></div>
  <?php if ((float)$r['estornado'] > 0): ?><div class="card"><span>Estornado</span><strong><?= brl($r['estornado']) ?></strong><small>já descontado do vendido</small></div><?php endif; ?>
</div>

<?php if (pode_editar_eventos() || $edEv['id']): ?>
<details class="cartao" <?= $edEv['id'] || isset($_GET['novo_evento']) ? 'open' : '' ?>>
  <summary><?= $edEv['id'] ? 'Editar evento' : 'Cadastrar evento' ?></summary>
  <form method="post" action="eventos.php?mes=<?= e($mes) ?>">
  <fieldset class="grade" <?= pode_editar_eventos() ? '' : 'disabled' ?>>
    <?= csrf_campo() ?><input type="hidden" name="evento_id" value="<?= (int)$edEv['id'] ?>">
    <label class="l2">Nome do evento*<input name="nome" required maxlength="120" placeholder="ex.: Jantar harmonizado de Natal" value="<?= e($edEv['nome']) ?>"></label>
    <label>Data*<input type="date" name="data_evento" required value="<?= e($edEv['data_evento']) ?>"></label>
    <label>Horário*<input type="time" name="horario" required value="<?= e(substr((string)$edEv['horario'], 0, 5)) ?>"></label>
    <label>Lugares<input type="number" name="capacidade" min="1" placeholder="sem limite" value="<?= e((string)$edEv['capacidade']) ?>"></label>
    <label>Preço por pessoa (R$)<input name="preco" inputmode="decimal" placeholder="0,00" value="<?= $edEv['preco'] !== '' && $edEv['preco'] !== null ? e(number_format((float)$edEv['preco'], 2, ',', '')) : '' ?>"></label>
    <label class="l2">Descrição<input name="descricao" maxlength="500" value="<?= e($edEv['descricao']) ?>"></label>
    <?php if ($edEv['id']): ?><label class="check l2"><input type="checkbox" name="ativo" <?= $edEv['ativo'] ? 'checked' : '' ?>> Ativo (aparece para lançar vendas)</label><?php endif; ?>
    <div class="l4 acoes">
      <?php if (pode_editar_eventos()): ?><button name="acao" value="evento_salvar">Salvar evento</button><?php endif; ?>
      <?php if ($edEv['id'] && eh_admin()): ?><button class="sec perigo" name="acao" value="evento_excluir" formnovalidate onclick="return confirm('Excluir este evento? Só é possível se não tiver vendas.')">Excluir evento</button><?php endif; ?>
      <?php if ($edEv['id']): ?><a class="btn sec" href="eventos.php?mes=<?= e($mes) ?>">Fechar</a><?php endif; ?>
    </div>
  </fieldset>
  </form>
  <?php if ($edEv['id']) mostrar_trilha('evento', $edEv['id']); ?>
</details>
<?php endif; ?>

<?php if (pode_editar_eventos() || $ed['id']): ?>
<details class="cartao" id="venda" <?= $abrirVenda ? 'open' : '' ?>>
  <summary><?= !$ed['id'] ? 'Registrar venda de evento' : ($podeForm ? 'Editar venda de evento' : 'Venda de evento (somente leitura)') ?></summary>
  <?php if ($ed['id'] && !$podeForm && pode_editar_eventos()): ?><div class="aviso erro">Presença já registrada: só o Administrador pode alterar esta venda.</div><?php endif; ?>
  <?php if (!$opcoes): ?><div class="aviso erro">Nenhum evento ativo para lançar vendas. Cadastre o evento primeiro.</div><?php endif; ?>
  <form method="post" action="eventos.php?mes=<?= e($mes) ?>" enctype="multipart/form-data">
  <fieldset class="grade" <?= $podeForm ? '' : 'disabled' ?>>
    <?= csrf_campo() ?><input type="hidden" name="id" value="<?= (int)$ed['id'] ?>">
    <label class="l2">Evento*
      <select name="evento_id" id="ev-sel" required>
        <option value="">— escolha —</option>
        <?php foreach ($opcoes as $o): $oc = evento_ocupacao($o['id']); ?>
          <option value="<?= (int)$o['id'] ?>" data-preco="<?= $o['preco'] !== null ? e(number_format((float)$o['preco'], 2, '.', '')) : '' ?>" <?= (int)$o['id'] === (int)$ed['evento_id'] ? 'selected' : '' ?>><?= e($o['nome'] . ' · ' . data_br($o['data_evento']) . ' ' . substr($o['horario'], 0, 5) . ($o['capacidade'] ? ' · ' . $oc . '/' . $o['capacidade'] . ' lugares' : '')) ?></option>
        <?php endforeach; ?>
      </select>
    </label>
    <div class="l2 busca-cli">
      <label for="cli-busca">Cliente</label>
      <input type="hidden" name="cliente_id" id="cli-id" value="<?= (int)$ed['cliente_id'] ?>">
      <input type="search" id="cli-busca" autocomplete="off" placeholder="Digite nome, telefone, CPF ou CNPJ (mín. 2 letras)" value="<?= $cliAtual ? e($cliAtual['nome'] . ($cliAtual['telefone'] ? ' · ' . $cliAtual['telefone'] : '')) : '' ?>">
      <div id="cli-res" class="autocomplete" hidden></div>
      <span class="sub" id="cli-dica"><?= $cliAtual ? 'Cliente escolhido.' : 'Cliente novo? Deixe a busca em branco e preencha os dados abaixo.' ?></span>
    </div>
    <?= exp_form_fiscal($cliFiscal, !$ed['id']) ?>
    <label>Novo cliente: telefone<input name="novo_telefone" value="<?= e($cliForm['_telefone'] ?? '') ?>"></label>
    <label>Novo cliente: e-mail<input type="email" name="novo_email" value="<?= e($cliForm['_email'] ?? '') ?>"></label>
    <label>Qtd. pessoas<input type="number" name="qtd" id="ev-qtd" min="1" value="<?= (int)$ed['qtd'] ?>"></label>
    <label>Valor pago (R$)<input name="valor_pago" id="ev-valor" inputmode="decimal" placeholder="preço × pessoas" value="<?= $ed['valor_pago'] !== '' ? e(number_format((float)$ed['valor_pago'], 2, ',', '')) : '' ?>"></label>
    <label>Modalidade
      <select name="modalidade">
        <option value="pix" <?= $ed['modalidade'] === 'pix' ? 'selected' : '' ?>>Pix</option>
        <option value="link" <?= $ed['modalidade'] === 'link' ? 'selected' : '' ?>>Link de pagamento</option>
      </select>
    </label>
    <label>Data do recebimento<input type="date" name="data_recebimento" value="<?= e($ed['data_recebimento']) ?>"></label>
    <label class="l2">Comprovante de pagamento (PDF ou imagem, até 5 MB)<input type="file" name="comprovante" accept=".pdf,image/jpeg,image/png,image/webp"></label>
    <label class="check l2"><input type="checkbox" name="recebido" <?= $ed['recebido'] ? 'checked' : '' ?>> Recebimento confirmado</label>
    <?php if ($ed['comprovante']): ?><label class="check l2"><input type="checkbox" name="remover_comprovante"> Remover comprovante atual</label><?php endif; ?>
    <?= exp_form_estorno($ed) ?>
    <?php if ($ed['id']): ?>
    <label>Presença<?= eh_admin() ? '' : ' (use os botões da lista)' ?>
      <select name="presenca" <?= eh_admin() ? '' : 'disabled' ?>>
        <?php foreach (['pendente', 'presente', 'ausente'] as $x): ?><option value="<?= $x ?>" <?= $ed['presenca'] === $x ? 'selected' : '' ?>><?= nome_presenca($x) ?></option><?php endforeach; ?>
      </select>
    </label>
    <?php endif; ?>
    <label class="l4">Comentário<input name="comentario" maxlength="255" placeholder="ex.: mesa para 4, 1 vegetariano" value="<?= e($ed['comentario']) ?>"></label>
    <?php if ($podeForm): ?><div class="l4 acoes"><button type="submit">Salvar</button></div><?php endif; ?>
  </fieldset>
  </form>
  <?php if ($ed['id']): ?>
    <p class="acoes">
      <?php if ($ed['comprovante']): ?><a class="btn peq sec" href="comprovante.php?tipo=evento&id=<?= (int)$ed['id'] ?>" target="_blank">Ver comprovante</a><?php endif; ?>
      <a class="btn peq sec" href="eventos.php?mes=<?= e($mes) ?>">Fechar</a>
    </p>
    <?php mostrar_trilha('evento_venda', $ed['id']); ?>
  <?php endif; ?>
</details>
<script>
(function () {
  var busca = document.getElementById('cli-busca'); if (!busca) return;
  var id = document.getElementById('cli-id'), res = document.getElementById('cli-res'), dica = document.getElementById('cli-dica'), t = null, ultimo = '';
  function limpar() { res.hidden = true; res.innerHTML = ''; }
  busca.addEventListener('input', function () {
    if (id.value !== '0' && window.expLimparCliente) window.expLimparCliente();
    id.value = 0; dica.textContent = 'Escolha um cliente da lista, ou deixe em branco para cadastrar um novo abaixo.';
    clearTimeout(t); var q = busca.value.trim();
    if (q.length < 2) { limpar(); return; }
    t = setTimeout(function () {
      ultimo = q;
      fetch('clientes_busca.php?q=' + encodeURIComponent(q), {credentials: 'same-origin'}).then(function (r) { return r.json(); }).then(function (lista) {
        if (q !== ultimo) return;
        res.innerHTML = '';
        if (!lista.length) { res.innerHTML = '<div class="vazio">Nenhum cliente encontrado.</div>'; res.hidden = false; return; }
        lista.forEach(function (c) {
          var b = document.createElement('button'); b.type = 'button';
          b.textContent = c.nome + (c.telefone ? ' · ' + c.telefone : '');
          b.addEventListener('click', function () { id.value = c.id; busca.value = b.textContent; dica.textContent = 'Cliente escolhido.'; limpar(); if (window.expPreencherCliente) window.expPreencherCliente(c); });
          res.appendChild(b);
        });
        res.hidden = false;
      }).catch(limpar);
    }, 250);
  });
  document.addEventListener('click', function (e) { if (!res.contains(e.target) && e.target !== busca) limpar(); });
  // Valor sugerido: preço por pessoa × quantidade (só enquanto o campo estiver vazio ou com a sugestão anterior).
  var sel = document.getElementById('ev-sel'), qtd = document.getElementById('ev-qtd'), val = document.getElementById('ev-valor'), sug = '';
  function sugerir() {
    var o = sel.options[sel.selectedIndex], p = o ? parseFloat(o.getAttribute('data-preco') || '') : NaN;
    if (isNaN(p) || (val.value !== '' && val.value !== sug)) return;
    sug = (p * Math.max(1, parseInt(qtd.value, 10) || 1)).toFixed(2).replace('.', ','); val.value = sug;
  }
  if (sel && qtd && val) { sel.addEventListener('change', sugerir); qtd.addEventListener('input', sugerir); }
})();
</script>
<?= exp_form_script() ?>
<?php endif; ?>

<?php foreach ($evMes as $ev): $vs = $porEvento[(int)$ev['id']] ?? []; $oc = array_sum(array_map(fn($x) => exp_ativo_venda($x) ? exp_pessoas($x) : 0, $vs)); ?>
<h2 id="ev-<?= (int)$ev['id'] ?>"><?= e($ev['nome']) ?> <small><?= data_br($ev['data_evento']) ?> · <?= dia_semana($ev['data_evento']) ?> · <?= e(substr($ev['horario'], 0, 5)) ?>h · <?= $oc ?><?= $ev['capacidade'] ? ' de ' . (int)$ev['capacidade'] . ' lugares' : ' pessoa(s)' ?><?= $ev['preco'] !== null ? ' · ' . brl($ev['preco']) . ' por pessoa' : '' ?><?= $ev['ativo'] ? '' : ' · inativo' ?></small>
  <?php if (pode_editar_eventos()): ?><a class="btn peq sec" href="eventos.php?mes=<?= e($mes) ?>&evento=<?= (int)$ev['id'] ?>">Editar evento</a> <a class="btn peq" href="eventos.php?mes=<?= e($mes) ?>&nova_venda=1&ev=<?= (int)$ev['id'] ?>#venda">Registrar venda</a><?php endif; ?>
</h2>
<?php if ($ev['capacidade'] && $oc > (int)$ev['capacidade']): ?><p class="aviso erro">Passou da lotação: <?= $oc ?> pessoas para <?= (int)$ev['capacidade'] ?> lugares.</p><?php endif; ?>
<?php if (!$vs): ?><div class="cartao vazio">Nenhuma venda registrada para este evento.</div><?php continue; endif; ?>
<div class="cartao rolagem"><table>
  <thead><tr><th>Cliente</th><th>Contato</th><th>Qtd</th><th>Valor</th><th>Modalidade</th><th>Pagamento</th><th>Presença</th><th>Comentário</th><th></th></tr></thead>
  <tbody>
  <?php foreach ($vs as $v): $alt = pode_alterar_evento_venda($v); ?>
    <tr>
      <td><?= e($v['nome']) ?></td>
      <td><?= e($v['telefone']) ?></td>
      <td><?= exp_pessoas($v) ?><?= exp_pessoas($v) !== (int)$v['qtd'] ? '<br><small class="sub">de ' . (int)$v['qtd'] . '</small>' : '' ?></td>
      <td><?= brl(exp_liquido($v)) ?><?= exp_estornado($v) > 0 ? '<br><small class="sub">pago ' . brl($v['valor_pago']) . '</small>' : '' ?></td>
      <td><?= $v['modalidade'] === 'pix' ? 'Pix' : 'Link' ?></td>
      <td>
        <?php if ($v['recebido']): ?><span class="tag ok">Recebido <?= data_br($v['data_recebimento']) ?></span><?php else: ?><span class="tag pend">Pendente</span><?php endif; ?>
        <?php if ($v['comprovante']): ?> <a href="comprovante.php?tipo=evento&id=<?= (int)$v['id'] ?>" target="_blank">comprovante</a><?php endif; ?>
        <?php if ($v['estorno'] !== 'nenhum'): ?> <span class="tag <?= $v['estorno'] === 'solicitado' ? 'pend' : 'neutra' ?>"><?= e(exp_estorno_rotulo($v)) ?></span><?php endif; ?>
      </td>
      <td><span class="tag <?= $v['presenca'] === 'presente' ? 'ok' : ($v['presenca'] === 'ausente' ? 'pend' : 'neutra') ?>"><?= e(nome_presenca($v['presenca'])) ?></span><?= exp_tags_nfse($v) ?></td>
      <td><?= e($v['comentario']) ?></td>
      <td class="acoes">
        <form method="post" action="eventos.php?mes=<?= e($mes) ?>">
          <?= csrf_campo() ?><input type="hidden" name="id" value="<?= (int)$v['id'] ?>">
          <?php if ($alt): ?>
            <?php if ($v['presenca'] === 'pendente'): ?>
              <button class="peq" name="acao" value="presente" onclick="return confirm('Confirmar a presença? Depois disso só o Administrador altera esta venda.')">Presente</button>
              <button class="peq sec" name="acao" value="ausente" onclick="return confirm('Registrar ausência? Depois disso só o Administrador altera esta venda.')">Ausente</button>
            <?php endif; ?>
            <?php if (!$v['recebido']): ?><button class="peq" name="acao" value="receber">Confirmar pgto.</button><?php endif; ?>
            <?php if ($v['email']): ?><button class="peq sec" name="acao" value="email" title="<?= $v['email_enviado_em'] ? 'Enviado em ' . date('d/m/Y H:i', strtotime($v['email_enviado_em'])) : 'Ainda não enviado' ?>"><?= $v['email_enviado_em'] ? 'Reenviar e-mail' : 'Enviar e-mail' ?></button><?php endif; ?>
          <?php endif; ?>
          <a class="btn peq sec" href="eventos.php?mes=<?= e($mes) ?>&editar=<?= (int)$v['id'] ?>#venda"><?= $alt ? 'Editar' : 'Ver' ?></a>
          <?php if (eh_admin()): ?><button class="peq perigo" name="acao" value="excluir" onclick="return confirm('Excluir esta venda?')">Excluir</button><?php endif; ?>
        </form>
      </td>
    </tr>
  <?php endforeach; ?>
  </tbody>
</table></div>
<?php endforeach; ?>
<?php if (!$evMes): ?><div class="cartao vazio">Nenhum evento neste mês.<?= pode_editar_eventos() ? ' Use "Cadastrar evento" acima.' : '' ?></div><?php endif; ?>
<?php require __DIR__ . '/inc/rodape.php'; ?>
