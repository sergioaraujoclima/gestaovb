<?php
// NFS-e de tours e eventos: participações confirmadas (presença "presente"), com os dados do tomador prontos para emitir
// no portal da prefeitura, e o controle de quais notas já foram emitidas.
require __DIR__ . '/inc/app.php';
exigir_login();
if (!pode_ver_nfse()) negar();
$pdo = db();
if (!exp_v16()) {
    $titulo = 'NFS-e';
    require __DIR__ . '/inc/topo.php';
    echo '<div class="aviso erro">' . (eh_admin() ? 'Esta tela precisa da migração do banco: rode no phpMyAdmin o arquivo migracao_v16.sql.' : 'A tela está em instalação. Tente novamente mais tarde.') . '</div>';
    require __DIR__ . '/inc/rodape.php';
    exit;
}
$mes = preg_match('/^\d{4}-\d{2}$/', $_GET['mes'] ?? '') ? $_GET['mes'] : date('Y-m');
$ver = in_array($_GET['ver'] ?? '', ['pendente', 'emitida', 'nao_emitir', 'todas'], true) ? $_GET['ver'] : 'pendente';
$tipo = in_array($_GET['tipo'] ?? '', ['tour', 'evento'], true) ? $_GET['tipo'] : '';
$ini = $mes . '-01'; $fim = date('Y-m-t', strtotime($ini));
$qs = fn($extra = []) => 'nfse.php?' . http_build_query(array_filter(['mes' => $mes, 'ver' => $ver, 'tipo' => $tipo] + $extra));

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check();
    if (!pode_marcar_nfse()) negar();
    $t = ($_POST['tipo_venda'] ?? '') === 'evento' ? 'evento' : 'tour';
    $tab = $t === 'evento' ? 'evento_vendas' : 'tour_vendas';
    $id = (int)($_POST['id'] ?? 0);
    $reg = linha($tab, $id);
    $acao = $_POST['acao'] ?? '';
    if (!$reg || !in_array($acao, ['emitida', 'nao_emitir', 'pendente'], true)) { flash('Registro não encontrado.', 'erro'); ir($qs()); }
    $num = mb_substr(texto_limpo($_POST['numero'] ?? ''), 0, 30);
    if ($acao === 'emitida' && $num === '') { flash('Informe o número da NFS-e emitida.', 'erro'); ir($qs() . '#n-' . $t . $id); }
    $pdo->prepare("UPDATE $tab SET nfse_status = ?, nfse_numero = ?, nfse_em = ?, nfse_por = ? WHERE id = ?")
        ->execute([$acao, $acao === 'emitida' ? $num : null, $acao === 'pendente' ? null : date('Y-m-d H:i:s'), $acao === 'pendente' ? null : $GLOBALS['USUARIO']['nome'], $id]);
    registrar_log($t === 'evento' ? 'evento_venda' : 'tour', $id, ['emitida' => 'NFS-e emitida', 'nao_emitir' => 'NFS-e: não será emitida', 'pendente' => 'NFS-e voltou para "a emitir"'][$acao],
        ($acao === 'emitida' ? 'Nº ' . $num . ' · ' : '') . valor_legivel('cliente_id', $reg['cliente_id']) . ' · ' . brl(exp_liquido($reg)));
    flash(['emitida' => 'NFS-e nº ' . $num . ' registrada.', 'nao_emitir' => 'Marcado: NFS-e não será emitida.', 'pendente' => 'Voltou para "a emitir".'][$acao]);
    ir($qs());
}

$cols = 'v.id, v.qtd, v.qtd_cancelada, v.valor_pago, v.valor_estornado, v.estorno, v.nfse_status, v.nfse_numero, v.nfse_em, v.nfse_por, v.presenca,
    c.id cliente_id, c.nome, c.tipo_pessoa, c.cpf, c.cnpj, c.cep, c.endereco, c.numero, c.complemento, c.bairro, c.cidade, c.uf, c.email, c.telefone';
$linhas = [];
if ($tipo !== 'evento') {
    $s = $pdo->prepare("SELECT 'tour' tipo_venda, v.data_tour data, v.horario, 'Tour' servico, $cols FROM tour_vendas v JOIN clientes c ON c.id = v.cliente_id
        WHERE v.presenca = 'presente' AND v.data_tour BETWEEN ? AND ?");
    $s->execute([$ini, $fim]); $linhas = array_merge($linhas, $s->fetchAll());
}
if ($tipo !== 'tour') {
    $s = $pdo->prepare("SELECT 'evento' tipo_venda, ev.data_evento data, ev.horario, ev.nome servico, $cols FROM evento_vendas v JOIN clientes c ON c.id = v.cliente_id JOIN eventos ev ON ev.id = v.evento_id
        WHERE v.presenca = 'presente' AND ev.data_evento BETWEEN ? AND ?");
    $s->execute([$ini, $fim]); $linhas = array_merge($linhas, $s->fetchAll());
}
$linhas = array_values(array_filter($linhas, fn($l) => exp_liquido($l) > 0));   // estorno total: não há nota a emitir
usort($linhas, fn($a, $b) => [$a['data'], $a['horario'], $a['nome']] <=> [$b['data'], $b['horario'], $b['nome']]);
$k = ['pendente' => [0, 0.0], 'emitida' => [0, 0.0], 'nao_emitir' => [0, 0.0], 'incompletos' => 0];
foreach ($linhas as $l) { $k[$l['nfse_status']][0]++; $k[$l['nfse_status']][1] += exp_liquido($l); if ($l['nfse_status'] === 'pendente' && cliente_fiscal_faltando($l)) $k['incompletos']++; }
$lista = $ver === 'todas' ? $linhas : array_values(array_filter($linhas, fn($l) => $l['nfse_status'] === $ver));
$descricao = fn($l) => ($l['tipo_venda'] === 'tour' ? 'Tour de enoturismo' : 'Ingresso para o evento ' . $l['servico']) . ' em ' . data_br($l['data']) . ' · ' . exp_pessoas($l) . ' pessoa(s)';

if (isset($_GET['exportar'])) {
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="nfse-' . $mes . '-' . $ver . '.csv"');
    $o = fopen('php://output', 'w');
    fwrite($o, "\xEF\xBB\xBF");
    fputcsv($o, ['Tipo', 'Data', 'Descrição do serviço', 'Valor (líquido)', 'Tomador', 'Pessoa', 'CPF/CNPJ', 'CEP', 'Endereço', 'Número', 'Complemento', 'Bairro', 'Cidade', 'UF', 'E-mail', 'Telefone', 'Situação', 'Nº NFS-e', 'Dados faltando'], ';', '"', '');
    foreach ($lista as $l) {
        $pj = $l['tipo_pessoa'] === 'PJ';
        fputcsv($o, [$l['tipo_venda'] === 'tour' ? 'Tour' : 'Evento', data_br($l['data']), $descricao($l), number_format(exp_liquido($l), 2, ',', ''), $l['nome'], $pj ? 'Jurídica' : 'Física',
            $pj ? $l['cnpj'] : $l['cpf'], $l['cep'], $l['endereco'], $l['numero'], $l['complemento'], $l['bairro'], $l['cidade'], $l['uf'], $l['email'], $l['telefone'],
            nome_nfse($l['nfse_status']), $l['nfse_numero'], implode(', ', cliente_fiscal_faltando($l))], ';', '"', '');
    }
    exit;
}

$ant = date('Y-m', strtotime($ini . ' -1 month'));
$prox = date('Y-m', strtotime($ini . ' +1 month'));
$podeMarcar = pode_marcar_nfse();
$titulo = 'NFS-e de tours e eventos';
require __DIR__ . '/inc/topo.php';
?>
<p class="sub">Participações confirmadas (presença marcada como <strong>presente</strong>) de <?= e(rotulo_mes($mes)) ?>, com o valor líquido (já sem estornos) e os dados do tomador para emitir no portal da prefeitura. Depois de emitir, registre o número aqui.</p>
<div class="filtro">
  <a class="btn sec" href="nfse.php?<?= e(http_build_query(['mes' => $ant, 'ver' => $ver, 'tipo' => $tipo])) ?>">‹</a>
  <form method="get" class="cob-filtro" style="margin:0">
    <input type="month" name="mes" value="<?= e($mes) ?>" onchange="this.form.submit()">
    <select name="ver" onchange="this.form.submit()"><?php foreach (['pendente' => 'A emitir', 'emitida' => 'Emitidas', 'nao_emitir' => 'Não emitir', 'todas' => 'Todas'] as $kk => $vv): ?><option value="<?= $kk ?>" <?= $ver === $kk ? 'selected' : '' ?>><?= $vv ?></option><?php endforeach; ?></select>
    <select name="tipo" onchange="this.form.submit()"><option value="">Tours e eventos</option><option value="tour" <?= $tipo === 'tour' ? 'selected' : '' ?>>Só tours</option><option value="evento" <?= $tipo === 'evento' ? 'selected' : '' ?>>Só eventos</option></select>
  </form>
  <a class="btn sec" href="nfse.php?<?= e(http_build_query(['mes' => $prox, 'ver' => $ver, 'tipo' => $tipo])) ?>">›</a>
  <a class="btn sec" href="<?= e($qs(['exportar' => 1])) ?>">Exportar Excel (CSV)</a>
</div>
<div class="cards">
  <div class="card<?= $k['pendente'][0] ? ' alerta' : '' ?>"><span>A emitir</span><strong><?= $k['pendente'][0] ?></strong><small><?= brl($k['pendente'][1]) ?></small></div>
  <div class="card"><span>Emitidas</span><strong><?= $k['emitida'][0] ?></strong><small><?= brl($k['emitida'][1]) ?></small></div>
  <div class="card"><span>Não emitir</span><strong><?= $k['nao_emitir'][0] ?></strong><small><?= brl($k['nao_emitir'][1]) ?></small></div>
  <div class="card<?= $k['incompletos'] ? ' alerta' : '' ?>"><span>Com dados faltando</span><strong><?= $k['incompletos'] ?></strong><small>complete a ficha antes de emitir</small></div>
</div>
<div class="cartao rolagem"><table class="cob">
  <thead><tr><th>Data · serviço</th><th class="num">Valor</th><th>Tomador</th><th>Endereço</th><th>Situação</th></tr></thead>
  <tbody>
  <?php foreach ($lista as $l): $pj = $l['tipo_pessoa'] === 'PJ'; $falta = cliente_fiscal_faltando($l); ?>
    <tr id="n-<?= e($l['tipo_venda'] . $l['id']) ?>">
      <td><?= data_br($l['data']) ?> <?= e(substr($l['horario'], 0, 5)) ?><br><small class="sub"><?= e($descricao($l)) ?></small></td>
      <td class="num"><?= brl(exp_liquido($l)) ?><?= exp_estornado($l) > 0 ? '<br><small class="sub">pago ' . brl($l['valor_pago']) . '</small>' : '' ?></td>
      <td><a href="clientes.php?editar=<?= (int)$l['cliente_id'] ?>"><?= e($l['nome']) ?></a><br><small class="sub"><?= $pj ? 'CNPJ ' . e($l['cnpj'] ?: '—') : 'CPF ' . e($l['cpf'] ?: '—') ?><?= $l['email'] ? ' · ' . e($l['email']) : '' ?></small>
        <?php if ($falta): ?><br><span class="tag pend">faltam: <?= e(implode(', ', $falta)) ?></span><?php endif; ?></td>
      <td><small><?= e(trim(($l['endereco'] ?: '') . ($l['numero'] ? ', ' . $l['numero'] : '') . ($l['complemento'] ? ' · ' . $l['complemento'] : ''), ', ')) ?: '—' ?><br><?= e(trim(($l['bairro'] ? $l['bairro'] . ' · ' : '') . ($l['cidade'] ?: '') . ($l['uf'] ? '/' . $l['uf'] : ''))) ?> <?= $l['cep'] ? 'CEP ' . e($l['cep']) : '' ?></small></td>
      <td class="quebra">
        <span class="tag <?= $l['nfse_status'] === 'emitida' ? 'ok' : ($l['nfse_status'] === 'pendente' ? 'pend' : 'neutra') ?>"><?= e(nome_nfse($l['nfse_status'])) ?><?= $l['nfse_numero'] ? ' nº ' . e($l['nfse_numero']) : '' ?></span>
        <?php if ($l['nfse_por']): ?><br><small class="sub"><?= e($l['nfse_por']) ?> · <?= date('d/m H:i', strtotime($l['nfse_em'])) ?></small><?php endif; ?>
        <?php if ($podeMarcar): ?>
        <form method="post" class="nfse-acoes"><?= csrf_campo() ?><input type="hidden" name="id" value="<?= (int)$l['id'] ?>"><input type="hidden" name="tipo_venda" value="<?= e($l['tipo_venda']) ?>">
          <?php if ($l['nfse_status'] === 'pendente'): ?>
            <input name="numero" maxlength="30" placeholder="nº da NFS-e" aria-label="Número da NFS-e"><button class="peq" name="acao" value="emitida">Emitida</button>
            <button class="link" name="acao" value="nao_emitir" onclick="return confirm('Marcar que esta NFS-e não será emitida?')">não emitir</button>
          <?php else: ?>
            <button class="link" name="acao" value="pendente" onclick="return confirm('Voltar esta NFS-e para &quot;a emitir&quot;?')">voltar para a emitir</button>
          <?php endif; ?>
        </form>
        <?php endif; ?>
      </td>
    </tr>
  <?php endforeach; if (!$lista): ?>
    <tr><td colspan="5" class="vazio"><?= $ver === 'pendente' ? 'Nenhuma NFS-e a emitir neste mês. 👍' : 'Nada encontrado com este filtro.' ?></td></tr>
  <?php endif; ?>
  </tbody>
</table></div>
<p class="sub">Aparecem só as vendas com presença confirmada e valor líquido maior que zero. A descrição do serviço é uma sugestão para a nota; o CSV traz todos os dados do tomador em colunas.</p>
<?php require __DIR__ . '/inc/rodape.php'; ?>
