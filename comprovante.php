<?php
require __DIR__ . '/inc/app.php';
exigir_login();
// ?tipo=evento: comprovante de uma venda de evento; sem tipo: de um tour.
$evento = ($_GET['tipo'] ?? '') === 'evento';
if ($evento ? !pode_ver_eventos() : !pode_ver_tours()) negar();
$st = db()->prepare('SELECT comprovante FROM ' . ($evento ? 'evento_vendas' : 'tour_vendas') . ' WHERE id = ?');
$st->execute([(int)($_GET['id'] ?? 0)]);
$nome = basename((string)$st->fetchColumn());
$caminho = DIR_COMPROVANTES . '/' . $nome;
if ($nome === '' || !is_file($caminho)) { http_response_code(404); exit('Comprovante não encontrado.'); }
header('Content-Type: ' . (new finfo(FILEINFO_MIME_TYPE))->file($caminho));
header('Content-Disposition: inline; filename="' . $nome . '"');
header('Content-Length: ' . filesize($caminho));
header('X-Content-Type-Options: nosniff');
readfile($caminho);
