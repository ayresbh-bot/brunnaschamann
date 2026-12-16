<?php
declare(strict_types=1);
require __DIR__.'/api/cp-core.php';
try {
 cp_session();$cfg=cp_settings();$db=cp_db();$notice='';$err=false;
 $admin=$db->query('SELECT * FROM admin WHERE id=1')->fetch();
 if(($_SERVER['REQUEST_METHOD']??'')==='POST'){
  cp_csrf();$action=$_POST['action']??'';
  try{
   if($action==='setup'){
    cp_limit('acesso',10,900);if($admin)throw new RuntimeException('O painel já foi configurado.');
    $code=(string)($_POST['code']??'');if(!hash_equals((string)$cfg['SETUP_CODE_HASH'],hash('sha256',trim($code))))throw new RuntimeException('Código de instalação incorreto.');
    $pass=(string)($_POST['password']??'');if(strlen($pass)<12||strlen($pass)>128)throw new RuntimeException('Use uma senha com pelo menos 12 caracteres.');
    $email=trim((string)($_POST['email']??''));if(!filter_var($email,FILTER_VALIDATE_EMAIL))throw new RuntimeException('Confira seu e-mail de acesso.');
    $db->prepare('INSERT INTO admin(id,email,password) VALUES(1,?,?)')->execute([$email,password_hash($pass,PASSWORD_DEFAULT)]);
    session_regenerate_id(true);$_SESSION['admin']=true;$_SESSION['admin_time']=time();$_SESSION['csrf']=bin2hex(random_bytes(32));header('Location: painel.php');exit;
   }elseif($action==='login'){
    cp_limit('acesso',10,900);if(!$admin||!hash_equals(strtolower($admin['email']),strtolower(trim((string)($_POST['email']??''))))||!password_verify((string)($_POST['password']??''),$admin['password']))throw new RuntimeException('E-mail ou senha incorretos.');
    session_regenerate_id(true);$_SESSION['admin']=true;$_SESSION['admin_time']=time();$_SESSION['csrf']=bin2hex(random_bytes(32));header('Location: painel.php');exit;
   }else{
    cp_admin();
    if($action==='logout'){$_SESSION=[];session_regenerate_id(true);header('Location: painel.php');exit;}
    if($action==='sync'){$o=cp_order((string)($_POST['id']??''));cp_reconcile($o);$notice='Situação consultada no Mercado Pago.';}
    elseif($action==='resend'){
     $o=cp_order((string)($_POST['id']??''));if($o['status']!=='approved'||!filter_var($o['email'],FILTER_VALIDATE_EMAIL))throw new RuntimeException('O pedido precisa estar aprovado e ter e-mail cadastrado.');
     cp_enqueue($o['id'],'buyer');$db->prepare("UPDATE outbox SET state='queued',attempts=0,available=0 WHERE order_id=? AND kind='buyer'")->execute([$o['id']]);$notice='Confirmação colocada na fila de reenvio.';
    }elseif($action==='queue'){$db->exec("UPDATE outbox SET state='queued',attempts=0,available=0 WHERE state='failed'");$r=cp_flush(4);$notice=$r['sent'].' e-mail(s) aceito(s) pelo SMTP; '.$r['failed'].' pendente(s). Aceitação não garante entrega; confira spam e remetente.';}
    elseif($action==='testmail'){cp_mail($cfg['NOTIFY_EMAIL']??'brunnaschamann@gmail.com','Teste de e-mail — Corpo Presente','<p>O envio de e-mails do Corpo Presente está configurado.</p><p>Este é um teste solicitado no painel. Nenhuma compra foi realizada.</p>','Este é um teste solicitado no painel Corpo Presente. Nenhuma compra foi realizada.');$notice='Teste aceito pelo SMTP. Confira a caixa de entrada e o spam.';}
    elseif($action==='import'){
     $count=0;foreach(array_slice(glob(cp_private().'/orders/*.json')?:[],0,2000) as $file){
      $old=json_decode((string)file_get_contents($file),true);$ref=$old['reference']??'';
      if(!is_array($old)||!is_string($ref)||!preg_match('/^[a-f0-9]{32}$/D',$ref))continue;
      $items=$old['items']??[];$title=implode(' + ',array_map(fn($i)=>(string)($i['title']??'Produto anterior'),$items));$product=(string)($items[0]['id']??'legacy');
      $q=$db->prepare('INSERT OR IGNORE INTO orders(id,product,title,cents,name,email,phone,created,status,payment_id,legacy) VALUES(?,?,?,?,?,?,?,?,?,?,1)');
      $q->execute([$ref,$product,$title?:'Compra anterior',(int)($old['total_cents']??0),'','','',(string)($old['created_at']??gmdate('c')),'unknown',isset($old['payment_id'])?(string)$old['payment_id']:null]);$count+=$q->rowCount();
     }$notice=$count.' pedido(s) anterior(es) importado(s). Abra cada um e consulte o Mercado Pago. Dados que não foram coletados podem continuar indisponíveis. Nenhum e-mail retroativo foi agendado.';
    }
   }
  }catch(Throwable $e){$notice=$action==='testmail'?'O teste não foi concluído. Confira SMTP_HOST, SMTP_USER, SMTP_PASS, SMTP_PORT, SMTP_SECURE e MAIL_FROM no config.php privado.':($e instanceof RuntimeException?$e->getMessage():'Não foi possível concluir esta operação.');$err=true;}
 }
 $logged=!empty($_SESSION['admin'])&&time()-(int)($_SESSION['admin_time']??0)<=1800;
 if($logged)$_SESSION['admin_time']=time();
 if($logged&&isset($_GET['email-preview'])){
  $o=['id'=>'EXEMPLO-DE-PREVIA','product'=>'dance-online-2027-launch','title'=>'Dança Feminina Online — ano de 2027','cents'=>11100,'name'=>'Alma em movimento'];header('Content-Type: text/html; charset=utf-8');echo cp_email($o)['html'];exit;
 }
}catch(Throwable $e){http_response_code(503);echo '<!doctype html><meta charset="utf-8"><h1>Painel em configuração</h1><p>'.cp_h($e->getMessage()).'</p>';exit;}
function cp_form(string $action,string $label,?string $id=null): string {return '<form method="post" style="display:inline-block"><input type="hidden" name="csrf" value="'.cp_h($_SESSION['csrf']).'"><input type="hidden" name="action" value="'.cp_h($action).'">'.($id?'<input type="hidden" name="id" value="'.cp_h($id).'">':'').'<button class="small-button secondary">'.cp_h($label).'</button></form>';}
function cp_date(string $s): string {try{return (new DateTimeImmutable($s))->setTimezone(new DateTimeZone('America/Sao_Paulo'))->format('d/m/Y H:i');}catch(Throwable $e){return '—';}}
function cp_contacts(array $o): string {$out='';if(preg_match('/^[1-9][0-9]{7,14}$/D',$o['phone']))$out.='<a target="_blank" rel="noopener" href="https://wa.me/'.cp_h($o['phone']).'?text='.rawurlencode('Olá, '.$o['name'].'! Aqui é a Brunna. Estou entrando em contato sobre '.$o['title'].'.').'">WhatsApp ↗</a>';if(filter_var($o['email'],FILTER_VALIDATE_EMAIL))$out.='<a href="mailto:'.cp_h($o['email']).'?subject='.rawurlencode($o['title']).'">Enviar e-mail ↗</a>';return $out?:'<span class="muted">Dados não coletados</span>';}
?>
<!doctype html><html lang="pt-BR"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><meta name="robots" content="noindex,nofollow"><title>Painel de vendas | Brunna Schamann</title><link rel="stylesheet" href="vendas.css?v=20261201-logo"></head><body>
<header class="top"><img class="brand" src="<?=cp_h($cfg['LOGO_URL'])?>" alt="Brunna Schamann"><div class="inline"><?php if($logged):?><a href="painel.php">Vendas</a><?=cp_form('logout','Sair')?><?php else:?><a href="./">Voltar ao site</a><?php endif;?></div></header>
<?php if(!$logged):?>
<main class="card login"><span class="eyebrow">Corpo Presente · acesso privado</span><h1><?=$admin?'Seu painel':'Vamos preparar seu painel'?></h1>
<?php if($notice):?><p class="notice error" role="status"><?=cp_h($notice)?></p><?php endif;?>
<form method="post"><input type="hidden" name="csrf" value="<?=cp_h($_SESSION['csrf'])?>"><input type="hidden" name="action" value="<?=$admin?'login':'setup'?>">
<?php if(!$admin):?><label><span>Código de instalação entregue no pacote</span><input name="code" type="password" autocomplete="off" required></label><?php endif;?>
<label><span>E-mail de acesso</span><input name="email" type="email" autocomplete="username" value="<?=cp_h((string)($cfg['NOTIFY_EMAIL']??'brunnaschamann@gmail.com'))?>" required></label><label><span><?=$admin?'Senha':'Crie sua senha (pelo menos 12 caracteres)'?></span><input name="password" type="password" minlength="<?=$admin?1:12?>" maxlength="128" autocomplete="<?=$admin?'current-password':'new-password'?>" required></label><button class="wide"><?=$admin?'Entrar':'Criar acesso e entrar'?></button></form>
<p class="muted">Seus dados e os das compradoras ficam em uma área protegida. A sessão expira após 30 minutos sem atividade.</p></main>
<?php else:?>
<main class="wrap"><span class="eyebrow">Corpo Presente · relacionamento e vendas</span><h1>Seus encontros começam aqui.</h1>
<?php if($notice):?><p class="notice <?=$err?'error':''?>" role="status"><?=cp_h($notice)?></p><?php endif;?>
<?php $detail=is_string($_GET['pedido']??null)?$_GET['pedido']:'';if($detail):try{$o=cp_order($detail);$q=$db->prepare('SELECT * FROM outbox WHERE order_id=?');$q->execute([$detail]);$emails=$q->fetchAll();?>
<section class="card detail"><a href="painel.php">← Voltar às vendas</a><h2><?=cp_h($o['title'])?></h2><p><span class="badge <?=cp_h($o['status'])?>"><?=cp_h(cp_status($o['status']))?></span></p><dl><dt>Compradora</dt><dd><?=cp_h($o['name']?:'Não informado')?></dd><dt>E-mail</dt><dd><?=cp_h($o['email']?:'Não coletado')?></dd><dt>WhatsApp</dt><dd><?=cp_h($o['phone']?'+'.$o['phone']:'Não coletado')?></dd><dt>Valor do produto</dt><dd><?=cp_money((int)$o['cents'])?></dd><dt>Cadastro</dt><dd><?=cp_date($o['created'])?></dd><dt>Pedido</dt><dd><?=cp_h($o['id'])?></dd><dt>Pagamento MP</dt><dd><?=cp_h($o['payment_id']?:'Ainda não identificado')?></dd></dl><p class="contact"><?=cp_contacts($o)?></p><div class="inline"><?=cp_form('sync','Consultar Mercado Pago',$o['id'])?><?php if($o['status']==='approved'&&filter_var($o['email'],FILTER_VALIDATE_EMAIL)):?><?=cp_form('resend','Reenviar confirmação',$o['id'])?><?php endif;?></div>
<h3>E-mails deste pedido</h3><?php if(!$emails):?><p class="muted">Nenhuma confirmação agendada. O envio é liberado após a aprovação.</p><?php endif;?><?php foreach($emails as $mail):?><p><strong><?=$mail['kind']==='buyer'?'Compradora':'Aviso para Brunna'?></strong> · <?=cp_h(['sent'=>'Aceito pelo SMTP','failed'=>'Falha; aguardando nova tentativa','cancelled'=>'Cancelado após atualização do pagamento','queued'=>'Na fila','sending'=>'Envio iniciado; se persistir, confira antes de reenviar'][$mail['state']]??$mail['state'])?> <?=$mail['sent_at']?'· '.cp_date($mail['sent_at']):''?></p><?php endforeach;?>
<p class="muted">O botão “Enviar e-mail” abre seu aplicativo de e-mail. “Reenviar confirmação” coloca a mensagem automática na fila novamente e pode gerar uma segunda mensagem.</p></section>
<?php }catch(Throwable $e){?><p class="notice error">Pedido não encontrado.</p><?php }else:
 $search=trim(is_string($_GET['busca']??null)?$_GET['busca']:'');$status=is_string($_GET['status']??null)?$_GET['status']:'';$product=is_string($_GET['produto']??null)?$_GET['produto']:'';$from=is_string($_GET['de']??null)?$_GET['de']:'';$until=is_string($_GET['ate']??null)?$_GET['ate']:'';
 $where=[];$params=[];
 if($search!==''){$where[]='(name LIKE ? OR email LIKE ? OR phone LIKE ? OR id LIKE ?)';$params=array_fill(0,4,'%'.substr($search,0,200).'%');}
 if($status!==''){$where[]='status=?';$params[]=$status;}if($product!==''){$where[]='product=?';$params[]=$product;}
 if(preg_match('/^\d{4}-\d{2}-\d{2}$/D',$from)){$where[]='created>=?';$params[]=(new DateTimeImmutable($from.' 00:00:00'))->setTimezone(new DateTimeZone('UTC'))->format('c');}
 if(preg_match('/^\d{4}-\d{2}-\d{2}$/D',$until)){$where[]='created<=?';$params[]=(new DateTimeImmutable($until.' 23:59:59'))->setTimezone(new DateTimeZone('UTC'))->format('c');}
 $sql=$where?' WHERE '.implode(' AND ',$where):'';$q=$db->prepare("SELECT COUNT(*) total,COALESCE(SUM(CASE WHEN status='approved' THEN cents ELSE 0 END),0) revenue,COALESCE(SUM(CASE WHEN status='approved' THEN 1 ELSE 0 END),0) paid FROM orders".$sql);$q->execute($params);$stats=$q->fetch();
 $page=max(1,(int)($_GET['pagina']??1));$q=$db->prepare('SELECT * FROM orders'.$sql.' ORDER BY created DESC LIMIT 30 OFFSET '.(($page-1)*30));$q->execute($params);$rows=$q->fetchAll();$queue=(int)$db->query("SELECT COUNT(*) FROM outbox WHERE state IN ('queued','failed','sending')")->fetchColumn();
?>
<div class="stats"><div class="stat"><span class="eyebrow">Pedidos no filtro</span><strong><?=(int)$stats['total']?></strong></div><div class="stat"><span class="eyebrow">Compras aprovadas</span><strong><?=(int)$stats['paid']?></strong></div><div class="stat"><span class="eyebrow">Valor bruto aprovado</span><strong><?=cp_money((int)$stats['revenue'])?></strong><span class="muted">Sem descontar taxas do Mercado Pago.</span></div></div>
<form method="get" class="toolbar"><label><span>Buscar compradora</span><input name="busca" value="<?=cp_h($search)?>" placeholder="Nome, e-mail, WhatsApp ou pedido"></label><label><span>Situação</span><select name="status"><option value="">Todas</option><?php foreach(['created','pending','in_process','approved','rejected','cancelled','refunded','charged_back','unknown'] as $s):?><option value="<?=$s?>" <?=$status===$s?'selected':''?>><?=cp_h(cp_status($s))?></option><?php endforeach;?></select></label><label><span>Produto</span><select name="produto"><option value="">Todos</option><?php foreach(cp_catalog() as $pid=>$p):?><option value="<?=cp_h($pid)?>" <?=$product===$pid?'selected':''?>><?=cp_h($p['title'])?></option><?php endforeach;?></select></label><label><span>De</span><input type="date" name="de" value="<?=cp_h($from)?>"></label><label><span>Até</span><input type="date" name="ate" value="<?=cp_h($until)?>"></label><button>Filtrar</button><a href="painel.php">Limpar filtros</a></form>
<div class="table-wrap"><table><thead><tr><th>Compradora</th><th>Produto</th><th>Data</th><th>Valor</th><th>Situação</th><th>Contato</th></tr></thead><tbody><?php if(!$rows):?><tr><td colspan="6">Nenhum pedido neste filtro.</td></tr><?php endif;?><?php foreach($rows as $o):?><tr><td><a href="?pedido=<?=cp_h($o['id'])?>"><strong><?=cp_h($o['name']?:'Compra anterior')?></strong></a><br><span class="muted"><?=cp_h($o['email']?:'E-mail não coletado')?></span></td><td><?=cp_h($o['title'])?></td><td style="white-space:nowrap"><?=cp_date($o['created'])?></td><td style="white-space:nowrap"><?=cp_money((int)$o['cents'])?></td><td><span class="badge <?=cp_h($o['status'])?>"><?=cp_h(cp_status($o['status']))?></span></td><td class="contact"><?=cp_contacts($o)?></td></tr><?php endforeach;?></tbody></table></div>
<div class="table-foot"><span class="muted">Página <?=$page?> · Até 30 pedidos por página</span><div class="inline"><?php if($page>1):?><a href="?<?=cp_h(http_build_query(array_replace($_GET,['pagina'=>$page-1])))?>">← Anterior</a><?php endif;?><?php if($page*30<(int)$stats['total']):?><a href="?<?=cp_h(http_build_query(array_replace($_GET,['pagina'=>$page+1])))?>">Próxima →</a><?php endif;?></div></div>
<section style="margin-top:35px"><h3>Confirmações e acompanhamento</h3><p><?=$queue?> e-mail(s) na fila, com falha ou em verificação.</p><div class="inline"><?=cp_form('queue','Processar fila de e-mails')?><?=cp_form('testmail','Testar e-mail para Brunna')?><?=cp_form('import','Importar pedidos anteriores')?><a href="?email-preview=1" target="_blank" rel="noopener">Ver layout do e-mail ↗</a></div><p class="muted">Arquivo para a tarefa agendada: <code><?=cp_h(cp_private().'/cp-worker.php')?></code></p><p class="muted">O processamento automático depende da tarefa agendada na Hostinger. Compras anteriores podem não ter nome, telefone ou e-mail registrados. Não há cadastro de WhatsApp retroativo garantido.</p></section>
<?php endif;?></main><?php endif;?><footer class="footer">Corpo Presente · Painel privado · Horário de Brasília</footer></body></html>
