<?php
// ---------- Tours e Eventos: regras comuns (v16) ----------
// Dados do tomador da NFS-e (na ficha do cliente), estorno total ou parcial, valor líquido e controle da NFS-e.

function exp_v16() {
    static $ok = null;
    if ($ok === null) {
        try { db()->query('SELECT valor_estornado FROM tour_vendas WHERE 1 = 0'); db()->query('SELECT id FROM evento_vendas WHERE 1 = 0'); db()->query('SELECT numero FROM clientes WHERE 1 = 0'); $ok = true; }
        catch (Throwable $ex) { $ok = false; }
    }
    return $ok;
}

// ----- Permissões dos Eventos (mesmos perfis de Tours + Gerente de enoturismo e eventos) -----
function pode_ver_eventos() { return tem_perfil('admin', 'cadastrador', 'consulta_tour', 'gerente_enoturismo'); }
function pode_editar_eventos() { return tem_perfil('admin', 'cadastrador', 'gerente_enoturismo'); }
function pode_alterar_evento_venda($v) { return eh_admin() || (pode_editar_eventos() && ($v['presenca'] ?? 'pendente') === 'pendente'); }
// NFS-e: quem vê a lista e quem marca como emitida.
function pode_ver_nfse() { return tem_perfil('admin', 'financeiro', 'cadastrador', 'gerente_geral', 'gerente_enoturismo'); }
function pode_marcar_nfse() { return tem_perfil('admin', 'financeiro', 'cadastrador'); }

// ----- Valor e pessoas líquidos (já descontado o estorno realizado) -----
// Sem a migração v16, "realizado" vale como estorno do valor inteiro (era o único caso possível).
function exp_liquido_sql($a = 'v') {
    $p = $a ? "$a." : '';
    return exp_v16() ? "({$p}valor_pago - CASE WHEN {$p}estorno = 'realizado' THEN {$p}valor_estornado ELSE 0 END)"
                     : "(CASE WHEN {$p}estorno = 'realizado' THEN 0 ELSE {$p}valor_pago END)";
}
function exp_pessoas_sql($a = 'v') {
    $p = $a ? "$a." : '';
    return exp_v16() ? "({$p}qtd - CASE WHEN {$p}estorno = 'realizado' THEN LEAST({$p}qtd_cancelada, {$p}qtd) ELSE 0 END)"
                     : "(CASE WHEN {$p}estorno = 'realizado' THEN 0 ELSE {$p}qtd END)";
}
// Venda que ainda vale (não foi estornada por inteiro): estorno parcial continua contando.
function exp_ativo_sql($a = 'v') {
    $p = $a ? "$a." : '';
    return exp_v16() ? "({$p}estorno IS NULL OR {$p}estorno <> 'realizado' OR {$p}valor_estornado < {$p}valor_pago)"
                     : "({$p}estorno IS NULL OR {$p}estorno IN ('nenhum', 'solicitado', 'negado'))";
}
function exp_estornado($v) { return ($v['estorno'] ?? '') === 'realizado' ? (array_key_exists('valor_estornado', $v) ? (float)$v['valor_estornado'] : (float)$v['valor_pago']) : 0.0; }
function exp_liquido($v) { return round((float)$v['valor_pago'] - exp_estornado($v), 2); }
function exp_pessoas($v) { return max(0, (int)$v['qtd'] - (($v['estorno'] ?? '') === 'realizado' ? (array_key_exists('qtd_cancelada', $v) ? min((int)$v['qtd_cancelada'], (int)$v['qtd']) : (int)$v['qtd']) : 0)); }
function exp_estorno_rotulo($v) {
    $e = $v['estorno'] ?? 'nenhum';
    if ($e !== 'realizado') return nome_estorno($e);
    $val = exp_estornado($v);
    return ($val + 0.004 < (float)$v['valor_pago'] ? 'Estorno parcial de ' : 'Estorno total de ') . brl($val);
}

// Lê o estorno do formulário. Devolve [dados, erro]. Estorno realizado exige valor (até o valor pago); total é o padrão.
function exp_estorno_do_post($valorPago, $qtd) {
    $st = in_array($_POST['estorno'] ?? '', ['nenhum', 'solicitado', 'realizado', 'negado'], true) ? $_POST['estorno'] : 'nenhum';
    $d = ['estorno' => $st];
    if (!exp_v16()) return [$d, null];
    $d += ['valor_estornado' => 0, 'estorno_data' => null, 'qtd_cancelada' => 0];
    if ($st !== 'realizado') return [$d, null];
    $txt = trim((string)($_POST['valor_estornado'] ?? ''));
    $val = $txt === '' ? (float)$valorPago : parse_valor($txt);
    if ($val <= 0) return [$d, 'Informe o valor estornado (maior que zero).'];
    if ($val > (float)$valorPago + 0.004) return [$d, 'O valor estornado (' . brl($val) . ') não pode ser maior que o valor pago (' . brl($valorPago) . ').'];
    $canc = max(0, (int)($_POST['qtd_cancelada'] ?? 0));
    if ($canc > (int)$qtd) return [$d, 'Pessoas canceladas não pode passar da quantidade de pessoas (' . (int)$qtd . ').'];
    if (abs($val - (float)$valorPago) < 0.005 && ($_POST['qtd_cancelada'] ?? '') === '') $canc = (int)$qtd;   // estorno total sem informar: todos cancelados
    $dt = preg_match('/^\d{4}-\d{2}-\d{2}$/', $_POST['estorno_data'] ?? '') ? $_POST['estorno_data'] : date('Y-m-d');
    return [['estorno' => 'realizado', 'valor_estornado' => round($val, 2), 'estorno_data' => $dt, 'qtd_cancelada' => $canc], null];
}

// ----- Dados do tomador da NFS-e (ficha do cliente) -----
// Obrigatórios: nome completo (ou razão social), CPF (ou CNPJ) válido, CEP e número.
function cliente_fiscal_faltando($c) {
    if (!$c) return ['cliente'];
    $f = [];
    $pj = ($c['tipo_pessoa'] ?? 'PF') === 'PJ';
    $nome = trim((string)($c['nome'] ?? ''));
    if ($pj ? mb_strlen($nome) < 3 : count(preg_split('/\s+/', $nome, -1, PREG_SPLIT_NO_EMPTY)) < 2) $f[] = $pj ? 'razão social' : 'nome completo';
    if ($pj ? !cnpj_valido((string)($c['cnpj'] ?? '')) : !cpf_valido((string)($c['cpf'] ?? ''))) $f[] = $pj ? 'CNPJ' : 'CPF';
    if (strlen(so_digitos($c['cep'] ?? '')) !== 8) $f[] = 'CEP';
    if (trim((string)($c['numero'] ?? '')) === '') $f[] = 'número';
    return $f;
}
// Lê o bloco "Dados para a NFS-e" do formulário. Devolve [campos da ficha, erro]. $id = cliente atual (0 = novo).
function cliente_fiscal_do_post($id) {
    $pdo = db();
    $tipo = ($_POST['f_tipo'] ?? 'PF') === 'PJ' ? 'PJ' : 'PF';
    $nome = mb_substr(texto_limpo($_POST['f_nome'] ?? ''), 0, 160);
    $doc = so_digitos($_POST['f_doc'] ?? '');
    $cep = so_digitos($_POST['f_cep'] ?? '');
    $num = mb_substr(texto_limpo($_POST['f_numero'] ?? ''), 0, 20);
    if ($tipo === 'PF' && count(preg_split('/\s+/', $nome, -1, PREG_SPLIT_NO_EMPTY)) < 2) return [null, 'Informe o nome completo do cliente (nome e sobrenome), como vai na NFS-e.'];
    if ($tipo === 'PJ' && mb_strlen($nome) < 3) return [null, 'Informe a razão social do cliente, como vai na NFS-e.'];
    if ($tipo === 'PF' && !cpf_valido($doc)) return [null, 'Informe um CPF válido para a NFS-e.'];
    if ($tipo === 'PJ' && !cnpj_valido($doc)) return [null, 'Informe um CNPJ válido para a NFS-e.'];
    if (strlen($cep) !== 8) return [null, 'Informe o CEP (8 dígitos) para a NFS-e.'];
    if ($num === '') return [null, 'Informe o número do endereço (ou "S/N") para a NFS-e.'];
    // O mesmo CPF/CNPJ em outro cliente: usar aquele cadastro (evita duplicar o tomador).
    $col = $tipo === 'PF' ? 'cpf' : 'cnpj';
    $s = $pdo->prepare("SELECT id, nome FROM clientes WHERE id <> ? AND REPLACE(REPLACE(REPLACE($col, '.', ''), '-', ''), '/', '') = ? LIMIT 1");
    $s->execute([(int)$id, $doc]);
    if ($o = $s->fetch()) return [null, ($tipo === 'PF' ? 'Este CPF' : 'Este CNPJ') . ' já está no cadastro de "' . $o['nome'] . '". Escolha esse cliente na busca.'];
    $uf = strtoupper(trim((string)($_POST['f_uf'] ?? '')));
    $d = ['tipo_pessoa' => $tipo, 'nome' => $nome, 'cep' => formatar_cep($cep), 'numero' => $num,
          'complemento' => vazio_null(mb_substr(texto_limpo($_POST['f_complemento'] ?? ''), 0, 60)),
          'endereco' => vazio_null(mb_substr(texto_limpo($_POST['f_endereco'] ?? ''), 0, 255)),
          'bairro' => vazio_null(mb_substr(texto_limpo($_POST['f_bairro'] ?? ''), 0, 100)),
          'cidade' => vazio_null(mb_substr(texto_limpo($_POST['f_cidade'] ?? ''), 0, 100)),
          'uf' => preg_match('/^[A-Z]{2}$/', $uf) ? $uf : (uf_por_cep($cep) ?: null)];
    if ($tipo === 'PF') $d['cpf'] = formatar_cpf($doc); else $d['cnpj'] = formatar_cnpj($doc);
    // Campos em branco no formulário não apagam o que já está na ficha.
    foreach (['complemento', 'endereco', 'bairro', 'cidade', 'uf'] as $k) if ($d[$k] === null) unset($d[$k]);
    return [$d, null];
}
// Cria o cliente (cadastro rápido) ou atualiza a ficha com os dados fiscais. Devolve o id.
function cliente_fiscal_gravar($id, $d, $origem) {
    $pdo = db();
    if ($id) {
        $antes = linha('clientes', $id);
        $pdo->prepare('UPDATE clientes SET ' . implode(' = ?, ', array_keys($d)) . ' = ? WHERE id = ?')->execute(array_merge(array_values($d), [$id]));
        registrar_alteracao('cliente', 'clientes', $id, $antes, 'Dados para NFS-e atualizados (' . $origem . ')');
        return $id;
    }
    [$tf, $e164] = normalizar_telefone($_POST['novo_telefone'] ?? '');
    $d += ['telefone' => $tf, 'telefone_e164' => $e164, 'email' => vazio_null(mb_strtolower(trim((string)($_POST['novo_email'] ?? '')))), 'origem' => $origem === 'evento' ? 'evento' : 'tour'];
    if ($d['tipo_pessoa'] === 'PF' && function_exists('sexo_por_nome') && ($sx = sexo_por_nome($d['nome']))) { $d['sexo'] = $sx; $d['sexo_presumido'] = 1; }
    $pdo->prepare('INSERT INTO clientes (' . implode(', ', array_keys($d)) . ') VALUES (' . implode(',', array_fill(0, count($d), '?')) . ')')->execute(array_values($d));
    $novo = (int)$pdo->lastInsertId();
    registrar_log('cliente', $novo, 'Inclusão', 'Cadastro rápido pelo lançamento de ' . ($origem === 'evento' ? 'evento' : 'tour') . ': ' . $d['nome']);
    return $novo;
}

// ----- Blocos de formulário (Tours e Eventos) -----
function exp_form_fiscal($cli, $obrigatorio) {
    $c = $cli ?: ['tipo_pessoa' => 'PF', 'nome' => '', 'cpf' => '', 'cnpj' => '', 'cep' => '', 'numero' => '', 'complemento' => '', 'endereco' => '', 'bairro' => '', 'cidade' => '', 'uf' => ''];
    $pj = ($c['tipo_pessoa'] ?? 'PF') === 'PJ';
    $falta = $cli ? cliente_fiscal_faltando($cli) : [];
    $r = $obrigatorio ? ' required' : '';
    ob_start(); ?>
    <fieldset class="l4 nfse-dados" id="nfse-dados">
      <legend>Dados para a NFS-e <?= $obrigatorio ? '<span class="sub">(obrigatórios: ficam na ficha do cliente)</span>' : '<span class="sub">(complete para emitir a NFS-e)</span>' ?></legend>
      <?php if ($cli && $falta): ?><p class="aviso erro" id="nfse-falta">Faltam na ficha deste cliente: <?= e(implode(', ', $falta)) ?>.</p><?php endif; ?>
      <div class="grade">
        <label>Tipo<select name="f_tipo" id="f-tipo"<?= $r ?>><option value="PF" <?= !$pj ? 'selected' : '' ?>>Pessoa física</option><option value="PJ" <?= $pj ? 'selected' : '' ?>>Pessoa jurídica</option></select></label>
        <label class="l2"><span><span id="f-nome-rot"><?= $pj ? 'Razão social' : 'Nome completo' ?></span>*</span><input name="f_nome" id="f-nome" maxlength="160" value="<?= e($c['nome']) ?>"<?= $r ?>></label>
        <label><span><span id="f-doc-rot"><?= $pj ? 'CNPJ' : 'CPF' ?></span>*</span><input name="f_doc" id="f-doc" inputmode="numeric" maxlength="18" value="<?= e($pj ? ($c['cnpj'] ?? '') : ($c['cpf'] ?? '')) ?>"<?= $r ?>></label>
        <label>CEP*<input name="f_cep" id="f-cep" inputmode="numeric" maxlength="9" placeholder="00000-000" value="<?= e($c['cep'] ?? '') ?>"<?= $r ?>></label>
        <label class="l2">Endereço (rua, avenida…)<input name="f_endereco" id="f-endereco" maxlength="255" value="<?= e($c['endereco'] ?? '') ?>"></label>
        <label>Número*<input name="f_numero" id="f-numero" maxlength="20" placeholder="ou S/N" value="<?= e($c['numero'] ?? '') ?>"<?= $r ?>></label>
        <label>Complemento<input name="f_complemento" id="f-complemento" maxlength="60" value="<?= e($c['complemento'] ?? '') ?>"></label>
        <label>Bairro<input name="f_bairro" id="f-bairro" maxlength="100" value="<?= e($c['bairro'] ?? '') ?>"></label>
        <label>Cidade<input name="f_cidade" id="f-cidade" maxlength="100" value="<?= e($c['cidade'] ?? '') ?>"></label>
        <label>UF<input name="f_uf" id="f-uf" maxlength="2" value="<?= e($c['uf'] ?? '') ?>" style="text-transform:uppercase"></label>
      </div>
      <p class="sub nfse-dica">Ao digitar o CEP, rua, bairro, cidade e UF são preenchidos automaticamente.</p>
    </fieldset>
    <?php return ob_get_clean();
}
function exp_form_estorno($ed) {
    $v16 = exp_v16();
    ob_start(); ?>
    <label>Estorno
      <select name="estorno" id="f-estorno">
        <?php foreach (['nenhum', 'solicitado', 'realizado', 'negado'] as $x): ?><option value="<?= $x ?>" <?= ($ed['estorno'] ?? 'nenhum') === $x ? 'selected' : '' ?>><?= nome_estorno($x) ?></option><?php endforeach; ?>
      </select>
    </label>
    <?php if ($v16): $real = ($ed['estorno'] ?? '') === 'realizado'; ?>
    <label class="est-campo"<?= $real ? '' : ' hidden' ?>>Valor estornado (R$)<input name="valor_estornado" id="f-valor-est" inputmode="decimal" placeholder="total = valor pago" value="<?= $real ? e(number_format((float)$ed['valor_estornado'], 2, ',', '')) : '' ?>"></label>
    <label class="est-campo"<?= $real ? '' : ' hidden' ?>>Pessoas canceladas<input type="number" name="qtd_cancelada" min="0" value="<?= $real ? (int)$ed['qtd_cancelada'] : '' ?>" placeholder="0"></label>
    <label class="est-campo"<?= $real ? '' : ' hidden' ?>>Data do estorno<input type="date" name="estorno_data" value="<?= e($real ? ($ed['estorno_data'] ?? '') : date('Y-m-d')) ?>"></label>
    <p class="l4 sub est-campo"<?= $real ? '' : ' hidden' ?>>Estorno parcial: informe só a parte devolvida (ex.: 1 pessoa de um grupo de 5). Em branco = estorno do valor inteiro. Os totais passam a usar o valor líquido (pago − estornado).</p>
    <?php endif; ?>
    <?php return ob_get_clean();
}
// Script dos dois blocos: tipo PF/PJ, CEP → endereço (ViaCEP), dados do cliente escolhido na busca e campos do estorno.
function exp_form_script() {
    ob_start(); ?>
<script>
(function () {
  var $ = function (id) { return document.getElementById(id); };
  var tipo = $('f-tipo');
  if (tipo) tipo.addEventListener('change', function () { var pj = tipo.value === 'PJ'; $('f-nome-rot').textContent = pj ? 'Razão social' : 'Nome completo'; $('f-doc-rot').textContent = pj ? 'CNPJ' : 'CPF'; });
  var cep = $('f-cep');
  if (cep) cep.addEventListener('input', function () {
    var d = cep.value.replace(/\D/g, ''); if (d.length !== 8) return;
    fetch('https://viacep.com.br/ws/' + d + '/json/').then(function (r) { return r.json(); }).then(function (j) {
      if (!j || j.erro) return;
      [['f-endereco', j.logradouro], ['f-bairro', j.bairro], ['f-cidade', j.localidade], ['f-uf', j.uf]].forEach(function (x) { if (x[1] && $(x[0])) $(x[0]).value = x[1]; });
      if ($('f-numero') && !$('f-numero').value) $('f-numero').focus();
    }).catch(function () {});
  });
  // Cliente escolhido na busca: traz os dados da ficha para o bloco da NFS-e.
  window.expPreencherCliente = function (c) {
    if (!$('nfse-dados')) return;
    var pj = c.tipo_pessoa === 'PJ';
    if (tipo) { tipo.value = pj ? 'PJ' : 'PF'; tipo.dispatchEvent(new Event('change')); }
    var map = {'f-nome': c.nome, 'f-doc': pj ? c.cnpj : c.cpf, 'f-cep': c.cep, 'f-endereco': c.endereco, 'f-numero': c.numero, 'f-complemento': c.complemento, 'f-bairro': c.bairro, 'f-cidade': c.cidade, 'f-uf': c.uf};
    Object.keys(map).forEach(function (k) { if ($(k)) $(k).value = map[k] || ''; });
    var f = $('nfse-falta'); if (f) f.hidden = true;
  };
  window.expLimparCliente = function () { ['f-nome', 'f-doc', 'f-cep', 'f-endereco', 'f-numero', 'f-complemento', 'f-bairro', 'f-cidade', 'f-uf'].forEach(function (k) { if ($(k)) $(k).value = ''; }); };
  var est = $('f-estorno');
  if (est) est.addEventListener('change', function () { document.querySelectorAll('.est-campo').forEach(function (el) { el.hidden = est.value !== 'realizado'; }); });
})();
</script>
    <?php return ob_get_clean();
}
function nome_nfse($s) { return ['pendente' => 'NFS-e a emitir', 'emitida' => 'NFS-e emitida', 'nao_emitir' => 'NFS-e não será emitida'][$s] ?? $s; }

// Os dados fiscais enviados diferem da ficha atual? (num tour antigo, só se valida o que foi mexido)
function exp_fiscal_mudou($cli) {
    if (!isset($_POST['f_nome'])) return false;
    $c = $cli ?: [];
    $pj = ($_POST['f_tipo'] ?? 'PF') === 'PJ';
    $par = [
        [$_POST['f_tipo'] ?? 'PF', $c['tipo_pessoa'] ?? 'PF'],
        [texto_limpo($_POST['f_nome'] ?? ''), texto_limpo($c['nome'] ?? '')],
        [so_digitos($_POST['f_doc'] ?? ''), so_digitos($pj ? ($c['cnpj'] ?? '') : ($c['cpf'] ?? ''))],
        [so_digitos($_POST['f_cep'] ?? ''), so_digitos($c['cep'] ?? '')],
        [texto_limpo($_POST['f_numero'] ?? ''), texto_limpo($c['numero'] ?? '')],
    ];
    foreach ($par as [$a, $b]) if ((string)$a !== (string)$b) return true;
    return false;
}
// Depois de um erro ao salvar: devolve [$ed com o que foi digitado, dados fiscais digitados] (uma vez só).
function exp_form_retomar($tipo, $ed) {
    $r = $_SESSION['form_exp'] ?? null;
    if (!$r || ($r['tipo'] ?? '') !== $tipo) return [$ed, null];
    unset($_SESSION['form_exp']);
    $p = $r['post'];
    foreach ($ed as $k => $v) if (array_key_exists($k, $p) && !in_array($k, ['comprovante', 'presenca'], true)) $ed[$k] = $p[$k];
    $ed['recebido'] = isset($p['recebido']) ? 1 : 0;
    $ed['id'] = (int)($p['id'] ?? 0);
    if (isset($p['valor_pago'])) $ed['valor_pago'] = parse_valor($p['valor_pago']);
    if (($p['estorno'] ?? '') === 'realizado') $ed['valor_estornado'] = parse_valor($p['valor_estornado'] ?? '0');
    $pj = ($p['f_tipo'] ?? 'PF') === 'PJ';
    $cli = isset($p['f_nome']) ? ['tipo_pessoa' => $pj ? 'PJ' : 'PF', 'nome' => $p['f_nome'] ?? '', 'cpf' => $pj ? '' : ($p['f_doc'] ?? ''), 'cnpj' => $pj ? ($p['f_doc'] ?? '') : '',
        'cep' => $p['f_cep'] ?? '', 'numero' => $p['f_numero'] ?? '', 'complemento' => $p['f_complemento'] ?? '', 'endereco' => $p['f_endereco'] ?? '',
        'bairro' => $p['f_bairro'] ?? '', 'cidade' => $p['f_cidade'] ?? '', 'uf' => $p['f_uf'] ?? '', '_telefone' => $p['novo_telefone'] ?? '', '_email' => $p['novo_email'] ?? ''] : null;
    return [$ed, $cli];
}
// Etiquetas da lista: situação da NFS-e (depois da presença) e aviso de ficha incompleta.
function exp_tags_nfse($v) {
    if (!exp_v16()) return '';
    $h = '';
    if (($v['presenca'] ?? '') === 'presente' && exp_liquido($v) > 0) {
        $st = $v['nfse_status'] ?? 'pendente';
        $h .= ' <a class="tag ' . ($st === 'emitida' ? 'ok' : ($st === 'pendente' ? 'pend' : 'neutra')) . '" href="nfse.php" title="' . e($st === 'emitida' && $v['nfse_numero'] ? 'Nº ' . $v['nfse_numero'] : 'Notas fiscais') . '">' . e(nome_nfse($st)) . '</a>';
    }
    if ($f = cliente_fiscal_faltando($v + ['tipo_pessoa' => 'PF'])) $h .= ' <span class="tag neutra" title="Faltam na ficha: ' . e(implode(', ', $f)) . '">faltam dados NFS-e</span>';
    return $h;
}

// ----- Eventos -----
function evento_resumo($ini, $fim) {
    $l = exp_liquido_sql('v'); $p = exp_pessoas_sql('v');
    $s = db()->prepare("SELECT COUNT(*) vendas, COALESCE(SUM($p),0) pessoas, COALESCE(SUM($l),0) total, COALESCE(SUM(v.valor_pago - $l),0) estornado,
        COALESCE(SUM(CASE WHEN v.recebido=1 THEN $l ELSE 0 END),0) recebido, COALESCE(SUM(CASE WHEN v.recebido=0 THEN $l ELSE 0 END),0) pendente
        FROM evento_vendas v JOIN eventos ev ON ev.id = v.evento_id WHERE ev.data_evento BETWEEN ? AND ?");
    $s->execute([$ini, $fim]);
    return $s->fetch();
}
// Lugares ocupados por evento (pessoas líquidas das vendas que valem).
function evento_ocupacao($eventoId, $ignorarVenda = 0) {
    $s = db()->prepare('SELECT COALESCE(SUM(' . exp_pessoas_sql('v') . '), 0) FROM evento_vendas v WHERE v.evento_id = ? AND v.id <> ? AND ' . exp_ativo_sql('v'));
    $s->execute([(int)$eventoId, (int)$ignorarVenda]);
    return (int)$s->fetchColumn();
}
function enviar_email_evento($vendaId) {
    if (!MAIL_ATIVO) return false;
    $st = db()->prepare('SELECT v.*, c.nome, c.email, ev.nome evento, ev.data_evento, ev.horario FROM evento_vendas v JOIN clientes c ON c.id = v.cliente_id JOIN eventos ev ON ev.id = v.evento_id WHERE v.id = ?');
    $st->execute([(int)$vendaId]);
    $v = $st->fetch();
    if (!$v || !filter_var((string)$v['email'], FILTER_VALIDATE_EMAIL)) return false;
    $corpo = '<div style="font-family:Arial,sans-serif;font-size:15px;color:#2a2326;max-width:560px">'
        . '<h2 style="color:#5c1a2b;font-family:Georgia,serif">Sua presença está confirmada!</h2>'
        . '<p>Olá, ' . e($v['nome']) . '!</p>'
        . '<p>Sua reserva para o evento <strong>' . e($v['evento']) . '</strong> na Vinícola Brasília está confirmada.</p>'
        . '<ul><li><strong>Data:</strong> ' . data_br($v['data_evento']) . ' (' . dia_semana($v['data_evento']) . ')</li>'
        . '<li><strong>Horário:</strong> ' . e(substr($v['horario'], 0, 5)) . 'h</li><li><strong>Pessoas:</strong> ' . exp_pessoas($v) . '</li></ul>'
        . '<p>Estamos ansiosos para receber você. Se precisar de algo, é só responder este e-mail.</p>'
        . '<p>Um brinde,<br><strong>' . e(MAIL_NOME) . '</strong></p></div>';
    $de = mb_encode_mimeheader(MAIL_NOME, 'UTF-8', 'B') . ' <' . MAIL_DE . '>';
    $cab = "MIME-Version: 1.0\r\nContent-Type: text/html; charset=UTF-8\r\nFrom: $de\r\nReply-To: " . MAIL_DE;
    $ok = @mail($v['email'], mb_encode_mimeheader('Sua reserva para ' . $v['evento'] . ' está confirmada', 'UTF-8', 'B'), $corpo, $cab, '-f' . MAIL_DE);
    if ($ok) db()->prepare('UPDATE evento_vendas SET email_enviado_em = NOW() WHERE id = ?')->execute([(int)$vendaId]);
    return $ok;
}
function exp_ativo_venda($v) { return ($v['estorno'] ?? '') !== 'realizado' || exp_estornado($v) + 0.004 < (float)$v['valor_pago']; }
