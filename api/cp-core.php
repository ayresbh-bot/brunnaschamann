<?php
declare(strict_types=1);
// Núcleo independente: preserva common.php e o checkout antigo.
ini_set('display_errors', '0');
date_default_timezone_set('America/Sao_Paulo');
function cp_json(array $body, int $status=200): never {
 http_response_code($status); header('Content-Type: application/json; charset=utf-8');
 header('Cache-Control: no-store'); header('X-Content-Type-Options: nosniff');
 echo json_encode($body, JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES); exit;
}
function cp_h(?string $s): string { return htmlspecialchars($s??'',ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8'); }
function cp_private(): string { return dirname(__DIR__,3).'/brunna-private'; }
function cp_settings(): array {
 static $cfg;
 if (isset($cfg)) return $cfg;
 $base=cp_private();
 if (!is_file($base.'/config.php') || !is_file($base.'/sales-config.php')) throw new RuntimeException('Instale sales-config.php na mesma pasta privada do config.php existente.');
 $old=require $base.'/config.php'; $new=require $base.'/sales-config.php';
 if (!is_array($old)||!is_array($new)) throw new RuntimeException('Configuração privada inválida.');
 $cfg=array_replace($old,$new);
 // Logo única para checkout, painel e confirmações por e-mail.
 $cfg['LOGO_URL']=rtrim((string)$cfg['APP_URL'],'/').'/assets/signature-verde.png?v=20261201';
 $url=(string)($cfg['APP_URL']??'');
 if (parse_url($url,PHP_URL_SCHEME)!=='https'||!parse_url($url,PHP_URL_HOST)||strlen((string)($cfg['APP_SECRET']??''))<32) throw new RuntimeException('Confira APP_URL e APP_SECRET na configuração adicional.');
 return $cfg;
}
function cp_db(): PDO {
 static $db; if (isset($db)) return $db;
 $dir=cp_private().'/sales'; if (!is_dir($dir)&&!mkdir($dir,0700,true)) throw new RuntimeException('A pasta privada precisa permitir gravação.');
 $db=new PDO('sqlite:'.$dir.'/sales.sqlite',null,null,[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC]);
 $db->exec('PRAGMA busy_timeout=10000; PRAGMA journal_mode=WAL; PRAGMA foreign_keys=ON;');
 $db->exec("CREATE TABLE IF NOT EXISTS orders(id TEXT PRIMARY KEY, product TEXT NOT NULL, title TEXT NOT NULL, cents INTEGER NOT NULL, name TEXT NOT NULL, email TEXT NOT NULL, phone TEXT NOT NULL, created TEXT NOT NULL, status TEXT NOT NULL DEFAULT 'created', payment_id TEXT, approved_at TEXT, legacy INTEGER NOT NULL DEFAULT 0, checked_at INTEGER NOT NULL DEFAULT 0);
 CREATE TABLE IF NOT EXISTS attempts(id TEXT PRIMARY KEY, order_id TEXT NOT NULL, fingerprint TEXT NOT NULL, payment_id TEXT, state TEXT NOT NULL, created TEXT NOT NULL, UNIQUE(order_id,fingerprint));
 CREATE TABLE IF NOT EXISTS outbox(id INTEGER PRIMARY KEY AUTOINCREMENT, order_id TEXT NOT NULL, kind TEXT NOT NULL, state TEXT NOT NULL DEFAULT 'queued', attempts INTEGER NOT NULL DEFAULT 0, available INTEGER NOT NULL DEFAULT 0, sent_at TEXT, UNIQUE(order_id,kind));
 CREATE TABLE IF NOT EXISTS admin(id INTEGER PRIMARY KEY CHECK(id=1), email TEXT NOT NULL, password TEXT NOT NULL);
 CREATE TABLE IF NOT EXISTS limits(key TEXT PRIMARY KEY, starts INTEGER NOT NULL, hits INTEGER NOT NULL);");
 @chmod($dir.'/sales.sqlite',0600); return $db;
}
function cp_catalog(): array { return [
 'dance-online-2027-launch'=>['title'=>'Dança Feminina Online — ano de 2027','cents'=>11100,'installments'=>3,'dance'=>true,'active'=>false],
 'dance-online-month'=>['title'=>'Dança Feminina Online — mensalidade','cents'=>11100,'installments'=>1,'dance'=>true],
 'dance-online-single'=>['title'=>'Dança Feminina Online — aula avulsa','cents'=>7000,'installments'=>1,'dance'=>true],
 'amara-anual-danca-infantil'=>['title'=>'Dança Infantil — plano anual 2027 (11 mensalidades)','cents'=>141075,'installments'=>1,'dance'=>false,'annual'=>true],
 'amara-anual-lira-infantil'=>['title'=>'Lira Infantil — plano anual 2027 (11 mensalidades)','cents'=>141075,'installments'=>1,'dance'=>false,'annual'=>true],
 'amara-anual-infantil-duas'=>['title'=>'Infantil — duas modalidades — plano anual 2027 (11 mensalidades)','cents'=>261250,'installments'=>1,'dance'=>false,'annual'=>true],
 'amara-anual-jazz'=>['title'=>'Jazz contemporâneo — plano anual 2027 (11 mensalidades)','cents'=>250800,'installments'=>1,'dance'=>false,'annual'=>true],
 'amara-anual-lira'=>['title'=>'Lira juvenil/adulto — plano anual 2027 (11 mensalidades)','cents'=>250800,'installments'=>1,'dance'=>false,'annual'=>true],
 'dance-online-annual-2027'=>['title'=>'Dança Feminina online — plano anual 2027 (11 mensalidades)','cents'=>115995,'installments'=>1,'dance'=>true,'annual'=>true],
 'amara-matricula-2027'=>['title'=>'Dança Amara 2027 — matrícula','cents'=>7000,'installments'=>1,'dance'=>false],
 'jornada-movimente-2027'=>['title'=>'Jornada Movimente-se 2027 — início em 13 de janeiro','cents'=>19700,'installments'=>6,'dance'=>false],
 'mentoria'=>['title'=>'Mentoria Movimente-SE — 10 semanas','cents'=>180000,'installments'=>6,'dance'=>false],
 'jornada'=>['title'=>'Jornada Detox Espiritual — 01/01/2027','cents'=>29700,'installments'=>5,'dance'=>false],
 ]; }
function cp_product(string $id, bool $allowArchived=false): array { $p=cp_catalog()[$id]??null; if (!$p || (!$allowArchived && ($p['active']??true)===false)) throw new InvalidArgumentException('Produto indisponível.'); return $p; }
function cp_money(int $cents): string { return 'R$ '.number_format($cents/100,2,',','.'); }
function cp_status(string $s): string { return ['created'=>'Cadastro iniciado','pending'=>'Aguardando pagamento','in_process'=>'Em análise','approved'=>'Aprovado','rejected'=>'Recusado','cancelled'=>'Cancelado','refunded'=>'Reembolsado','charged_back'=>'Contestado','authorized'=>'Autorizado','unknown'=>'Em verificação'][$s]??'Em verificação'; }
function cp_session(): void {
 if (session_status()===PHP_SESSION_ACTIVE) return;
 if (PHP_SAPI!=='cli' && (($_SERVER['HTTPS']??'')==='off'||empty($_SERVER['HTTPS']))) throw new RuntimeException('Acesse usando HTTPS.');
 session_name('cp_sales'); ini_set('session.use_strict_mode','1');
 session_set_cookie_params(['secure'=>true,'httponly'=>true,'samesite'=>'Lax','path'=>'/']); session_start();
 if (empty($_SESSION['csrf'])) $_SESSION['csrf']=bin2hex(random_bytes(32));
 header('Cache-Control: no-store'); header('X-Frame-Options: DENY'); header('Referrer-Policy: same-origin'); header('X-Content-Type-Options: nosniff');
}
function cp_csrf(): void {
 cp_session(); $token=$_SERVER['HTTP_X_CSRF_TOKEN']??($_POST['csrf']??'');
 if (!is_string($token)||!hash_equals($_SESSION['csrf'],$token)) cp_json(['error'=>'Sua sessão expirou. Atualize a página.'],403);
 $origin=$_SERVER['HTTP_ORIGIN']??'';$base=rtrim(cp_settings()['APP_URL'],'/');
 if ($origin!=='' && $origin!==$base) cp_json(['error'=>'Origem inválida. Abra o checkout pelo endereço principal do site.'],403);
}
function cp_limit(string $action,int $max,int $seconds): void {
 $db=cp_db();$key=hash('sha256',($_SERVER['REMOTE_ADDR']??'cli').'|'.$action);$now=time();
 $q=$db->prepare('INSERT INTO limits(key,starts,hits) VALUES(?,?,1) ON CONFLICT(key) DO UPDATE SET hits=CASE WHEN starts<? THEN 1 ELSE hits+1 END, starts=CASE WHEN starts<? THEN ? ELSE starts END');$q->execute([$key,$now,$now-$seconds,$now-$seconds,$now]);
 $q=$db->prepare('SELECT hits FROM limits WHERE key=?');$q->execute([$key]);if((int)$q->fetchColumn()>$max) cp_json(['error'=>'Muitas tentativas. Aguarde alguns minutos.'],429);
}
function cp_buyer(array $b): array {
 foreach(['name','email','phone'] as $k) if (!isset($b[$k])||!is_string($b[$k])) throw new InvalidArgumentException('Preencha nome, e-mail e WhatsApp.');
 $name=trim(preg_replace('/\s+/u',' ',$b['name'])??''); $email=trim($b['email']); $phone=preg_replace('/\D/','',$b['phone']);
 if (strlen($name)<3||strlen($name)>150||preg_match('/[\x00-\x1f\x7f]/',$name)) throw new InvalidArgumentException('Informe seu nome completo.');
 if (strlen($email)>254||!filter_var($email,FILTER_VALIDATE_EMAIL)) throw new InvalidArgumentException('Confira seu e-mail.');
 if (strlen($phone)===10||strlen($phone)===11) $phone='55'.$phone;
 if (!preg_match('/^[1-9][0-9]{7,14}$/D',$phone)) throw new InvalidArgumentException('Informe o WhatsApp com código do país e DDD.');
 return ['name'=>$name,'email'=>$email,'phone'=>$phone];
}
function cp_order(string $id): array { if(!preg_match('/^[a-f0-9]{32}$/D',$id)) throw new InvalidArgumentException('Pedido inválido.');$q=cp_db()->prepare('SELECT * FROM orders WHERE id=?');$q->execute([$id]);$o=$q->fetch();if(!$o) throw new InvalidArgumentException('Pedido não encontrado.');return $o; }
function cp_owned(string $id): array { cp_session(); if(!isset($_SESSION['orders'][$id])) cp_json(['error'=>'Pedido não pertence a esta sessão.'],403);return cp_order($id); }
function cp_admin(): void {cp_session();if(empty($_SESSION['admin'])||time()-(int)($_SESSION['admin_time']??0)>1800){unset($_SESSION['admin']);cp_json(['error'=>'Entre novamente no painel.'],401);}$_SESSION['admin_time']=time();}
class CpProviderException extends RuntimeException { public function __construct(string $message,public bool $definitive){parent::__construct($message);} }
function cp_api(string $method,string $path,?array $body=null,?string $idem=null): array {
 if (!function_exists('curl_init')) throw new RuntimeException('Ative a extensão cURL do PHP na Hostinger.');
 $cfg=cp_settings();$token=$cfg['MP_ACCESS_TOKEN']??'';if(!is_string($token)||$token==='') throw new RuntimeException('Falta MP_ACCESS_TOKEN no config.php privado.');
 $headers=['Authorization: Bearer '.$token,'Content-Type: application/json'];if($idem)$headers[]='X-Idempotency-Key: '.$idem;
 if(!str_starts_with($path,'/')) throw new RuntimeException('Caminho inválido.');
 $ch=curl_init('https://api.mercadopago.com'.$path);curl_setopt_array($ch,[CURLOPT_RETURNTRANSFER=>true,CURLOPT_TIMEOUT=>25,CURLOPT_CONNECTTIMEOUT=>8,CURLOPT_CUSTOMREQUEST=>$method,CURLOPT_HTTPHEADER=>$headers]);
 if($body!==null)curl_setopt($ch,CURLOPT_POSTFIELDS,json_encode($body,JSON_UNESCAPED_UNICODE));
 $raw=curl_exec($ch);$code=(int)curl_getinfo($ch,CURLINFO_HTTP_CODE);curl_close($ch);
 $data=is_string($raw)?json_decode($raw,true):null;
 if ($raw===false||!is_array($data)||$code<200||$code>=300) {
  // Não registra tokens, documento nem a resposta integral do provedor.
  error_log('Corpo Presente: Mercado Pago HTTP '.$code);
  throw new CpProviderException($code>=400&&$code<500?'O Mercado Pago recusou os dados desta solicitação. Confira os dados informados; se persistir, fale com Brunna.':'O Mercado Pago não confirmou esta tentativa. Não tente pagar de novo com outro meio antes de verificar o pedido.',$code>=400&&$code<500&&$code!==408&&$code!==429);
 }
 return $data;
}
function cp_hook_token(string $ref): string { return hash_hmac('sha256',$ref,cp_settings()['APP_SECRET']); }
function cp_validate_payment(array $o,array $p): void {
 if ((string)($p['external_reference']??'')!==$o['id']||($p['currency_id']??'')!=='BRL'||(int)round((float)($p['transaction_amount']??0)*100)!==(int)$o['cents']) throw new RuntimeException('Pagamento não corresponde ao pedido.');
 if (!preg_match('/^[0-9]{1,25}$/D',(string)($p['id']??''))) throw new RuntimeException('Pagamento inválido.');
}
function cp_apply_payment(array $p): array {
 $o=cp_order((string)($p['external_reference']??''));cp_validate_payment($o,$p);
 $s=(string)($p['status']??'unknown');$pid=(string)$p['id'];$db=cp_db();
 if($o['payment_id']&&$o['payment_id']!==$pid&&in_array($o['status'],['approved','pending','in_process','authorized','refunded','charged_back'],true)&&$s!=='approved')return $o;
 // Reconsulta o provedor em cada atualização; uma notificação nunca determina o status sozinha.
 if((int)$o['legacy']){
  $payer=$p['payer']??[];$name=trim((string)($payer['first_name']??'').' '.(string)($payer['last_name']??''));$email=(string)($payer['email']??'');
  $phone=preg_replace('/\D/','',(string)($payer['phone']['area_code']??'').(string)($payer['phone']['number']??''));
  if(strlen($phone)===10||strlen($phone)===11)$phone='55'.$phone;
  if(!preg_match('/^[1-9][0-9]{7,14}$/D',$phone))$phone='';
  $db->prepare('UPDATE orders SET name=?,email=?,phone=? WHERE id=?')->execute([$name?:$o['name'],filter_var($email,FILTER_VALIDATE_EMAIL)?$email:$o['email'],$phone?:$o['phone'],$o['id']]);
 }
 $q=$db->prepare('UPDATE orders SET status=?,payment_id=?,approved_at=? WHERE id=?');$q->execute([$s,$pid,$p['date_approved']??null,$o['id']]);
 if(in_array($s,['refunded','charged_back','cancelled'],true))$db->prepare("UPDATE outbox SET state='cancelled' WHERE order_id=? AND state IN ('queued','failed')")->execute([$o['id']]);
 $db->prepare('UPDATE attempts SET payment_id=?,state=? WHERE order_id=? AND (payment_id=? OR payment_id IS NULL)')->execute([$pid,$s,$o['id'],$pid]);
 if($s==='approved'&&!(int)$o['legacy']){
  cp_enqueue($o['id'],'seller');
  if(!(int)$o['legacy']&&filter_var($o['email'],FILTER_VALIDATE_EMAIL))cp_enqueue($o['id'],'buyer');
 }
 return cp_order($o['id']);
}
function cp_enqueue(string $id,string $kind): void {cp_db()->prepare("INSERT OR IGNORE INTO outbox(order_id,kind) VALUES(?,?)")->execute([$id,$kind]);}
function cp_reconcile(array $o): array {
 cp_db()->prepare('UPDATE orders SET checked_at=? WHERE id=?')->execute([time(),$o['id']]);
 if($o['payment_id'])return cp_apply_payment(cp_api('GET','/v1/payments/'.rawurlencode($o['payment_id'])));
 $data=cp_api('GET','/v1/payments/search?external_reference='.rawurlencode($o['id']).'&sort=date_created&criteria=desc&limit=20');
 $results=$data['results']??[];if(!$results)return $o;
 // Um pagamento aprovado tem precedência sobre tentativas recusadas.
 foreach($results as $p)if(($p['status']??'')==='approved')return cp_apply_payment($p);
 return cp_apply_payment($results[0]);
}
function cp_mail(string $to,string $subject,string $html,string $text): bool {
 $cfg=cp_settings();$from=$cfg['MAIL_FROM']??'';
 if(!filter_var($to,FILTER_VALIDATE_EMAIL)||!filter_var($from,FILTER_VALIDATE_EMAIL)||strpbrk($to.$from,"\r\n")!==false)throw new RuntimeException('Confira os endereços de e-mail.');
 foreach(['SMTP_HOST','SMTP_USER','SMTP_PASS'] as $k)if(empty($cfg[$k]))throw new RuntimeException('Configure o SMTP no config.php privado.');
 if(!extension_loaded('openssl'))throw new RuntimeException('A extensão OpenSSL do PHP está desativada.');
 cp_load_mailer();
 $m=new \PHPMailer\PHPMailer\PHPMailer(true);$m->isSMTP();$m->Host=$cfg['SMTP_HOST'];$m->Port=(int)($cfg['SMTP_PORT']??465);$m->SMTPAuth=true;$m->Username=$cfg['SMTP_USER'];$m->Password=$cfg['SMTP_PASS'];
 $secure=$cfg['SMTP_SECURE']??'ssl';if(!in_array($secure,['ssl','tls'],true)||!in_array($m->Port,[465,587],true))throw new RuntimeException('Confira porta e segurança SMTP.');
 $m->SMTPSecure=$secure==='ssl'?'ssl':'tls';$m->Timeout=15;$m->SMTPDebug=0;$m->CharSet='UTF-8';
 $m->setFrom($from,'Brunna Schamann');$m->addAddress($to);$m->addReplyTo($from,'Brunna Schamann');$m->Subject=$subject;$m->isHTML(true);$m->Body=$html;$m->AltBody=$text;return $m->send();
}
function cp_email(array $o): array {
 $cfg=cp_settings();$dance=(bool)(cp_catalog()[$o['product']]['dance']??false);
 $first=explode(' ',trim($o['name']))[0]?:'querida alma em movimento';
 $content='<p style="font-size:15px;line-height:1.8">Olá, '.cp_h($first).'!</p><p style="font-size:15px;line-height:1.8">Seu pagamento foi aprovado e sua inscrição está confirmada.</p>';
 if($dance){
  $title='Vamos dançar<br><em>a vida juntas?</em>';
  $content.='<p style="font-size:15px;line-height:1.8">Que alegria ter você comigo na <strong>Dança Feminina Online 2027</strong>. Mais do que uma aula, esse será o nosso encontro semanal para sentir, celebrar e relembrar a vida através do corpo.</p><div style="padding:24px;background:#e9ede2;margin:25px 0"><p style="font:26px Georgia,serif;margin:0 0 12px">Segundas, às 19h30</p><p style="font-size:14px;line-height:1.8;margin:0">Ao vivo pelo Google Meet · 45 minutos<br>De 11 de janeiro a 13 de dezembro de 2027<br>Horário de Brasília</p></div><h2 style="font:28px Georgia,serif;font-weight:normal">Seu próximo passo</h2><p style="font-size:15px;line-height:1.8">Entre no nosso grupo exclusivo para receber as orientações e acompanhar os próximos passos da turma.</p><table role="presentation" width="100%" cellspacing="0" cellpadding="0"><tr><td bgcolor="#344a3d" align="center"><a href="'.cp_h($cfg['GROUP_URL']).'" style="display:block;color:#fff;padding:20px 14px;text-decoration:none;font:bold 12px/1.5 Arial,sans-serif;letter-spacing:1px">ENTRAR NO GRUPO DA DANÇA FEMININA</a></td></tr></table><p style="font-size:12px;line-height:1.7;color:#747b6f">Convite exclusivo para participantes da Dança Feminina Online.</p><p style="font-size:15px;line-height:1.8">Você não precisa saber dançar. Só precisa se permitir começar.</p>';
 }else{$title='Seu próximo movimento<br><em>começa aqui.</em>';$content.='<p style="font-size:15px;line-height:1.8">Obrigada pela confiança no meu trabalho. Para combinar os próximos passos de <strong>'.cp_h($o['title']).'</strong>, <a href="https://wa.me/5551994321103" style="color:#344a3d">fale comigo pelo WhatsApp</a>.</p>';}
 if(cp_catalog()[$o['product']]['annual']??false)$content.='<p style="font-size:15px;line-height:1.8">Seu plano anual corresponde a 11 mensalidades, com 5% de desconto. Não há cobrança de matrícula neste plano.</p>';
 if($o['product']==='amara-matricula-2027')$content.='<p style="font-size:15px;line-height:1.8">Recebemos seu pagamento de matrícula da Dança Amara 2027. As mensalidades serão pagas via Pix. Fale comigo pelo WhatsApp para confirmar a modalidade e os próximos passos.</p>';
 if($o['product']==='dance-online-month')$content.='<p style="font-size:15px;line-height:1.8">Este pagamento corresponde a uma mensalidade.</p>';
 if($o['product']==='dance-online-single')$content.='<p style="font-size:15px;line-height:1.8">Este pagamento corresponde a uma aula avulsa. Fale comigo pelo WhatsApp para combinar a data e receber o link da aula.</p>';
 $summary='<div style="margin-top:28px;padding-top:20px;border-top:1px solid #dedfd4;font-size:12px;line-height:1.8;color:#6e7768">'.cp_h($o['title']).'<br>Total do produto: '.cp_h(cp_money((int)$o['cents'])).'<br>Pedido: '.cp_h($o['id']).'</div>';
 $html='<!doctype html><html lang="pt-BR"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"></head><body style="margin:0;background:#eeede6;color:#263b31;font-family:Arial,Helvetica,sans-serif"><table role="presentation" width="100%" cellspacing="0" cellpadding="0"><tr><td align="center" style="padding:30px 12px"><table role="presentation" width="600" cellspacing="0" cellpadding="0" style="width:100%;max-width:600px;background:#f8f7f1"><tr><td align="center" style="padding:26px 30px;border-bottom:1px solid #dedfd4"><img src="'.cp_h($cfg['LOGO_URL']).'" width="290" alt="Brunna Schamann" style="display:block;width:100%;max-width:290px;height:auto;border:0"><p style="font-size:10px;letter-spacing:3px;color:#657062;margin-top:18px">MOVIMENTO · ARTE · CONSCIÊNCIA</p></td></tr><tr><td style="padding:35px 30px"><p style="font-size:11px;letter-spacing:2px;color:#66745d">INSCRIÇÃO CONFIRMADA</p><h1 style="font:normal 36px/1.2 Georgia,serif;margin:20px 0 25px">'.$title.'</h1>'.$content.'<p style="font-size:15px;line-height:1.8;margin-top:28px">Te espero com carinho,<br><span style="font:italic 25px Georgia,serif">Brunna</span></p>'.$summary.'</td></tr><tr><td style="padding:24px 30px;border-top:1px solid #dedfd4;font-size:12px;line-height:1.8;color:#6e7768">Dúvidas? <a href="https://wa.me/5551994321103" style="color:#344a3d">Fale comigo pelo WhatsApp.</a><br>Mensagem de confirmação da sua compra.<br>Brunna Schamann · Corpo Presente · Florianópolis</td></tr></table></td></tr></table></body></html>';
 $text='Olá, '.$first.'! Seu pagamento foi aprovado. '.$o['title'].'. Total do produto: '.cp_money((int)$o['cents']).'. Pedido: '.$o['id'].'.';
 if($dance)$text.=' Segundas, 19h30, Google Meet, 45 min. De 11/01 a 13/12/2027. Entre no grupo: '.$cfg['GROUP_URL'];
 else $text.=' Combine os próximos passos pelo WhatsApp: https://wa.me/5551994321103';
 return ['subject'=>$dance?'Sua dança em 2027 começa aqui':'Sua compra foi confirmada — Brunna Schamann','html'=>$html,'text'=>$text];
}
function cp_flush(int $limit=4): array {
 // Serializa entregas. Um envio interrompido fica "sending", visível como incerto para revisão manual.
 $lock=fopen(cp_private().'/sales/outbox.lock','c');if(!$lock||!flock($lock,LOCK_EX|LOCK_NB))return ['sent'=>0,'failed'=>0];
 $db=cp_db();$rows=$db->query("SELECT * FROM outbox WHERE state IN ('queued','failed') AND attempts<6 AND available<=".time()." ORDER BY id LIMIT ".max(1,min(50,$limit)))->fetchAll();$sent=0;$failed=0;
 foreach($rows as $r){
  $o=cp_order($r['order_id']);if($o['status']!=='approved')continue;
  $db->prepare("UPDATE outbox SET state='sending',attempts=attempts+1 WHERE id=?")->execute([$r['id']]);
  try{
   if($r['kind']==='buyer'){$m=cp_email($o);$to=$o['email'];}
   else {$m=['subject'=>'Compra aprovada — '.$o['title'],'html'=>'<p>Nova compra aprovada.</p><p>'.cp_h($o['name']).'<br>'.cp_h($o['email']).'<br>WhatsApp: '.cp_h($o['phone']).'<br>'.cp_h($o['title']).'<br>'.cp_h(cp_money((int)$o['cents'])).'</p><p>Pedido: '.cp_h($o['id']).'</p>','text'=>'Nova compra aprovada: '.$o['title'].' | '.$o['name'].' | '.$o['email'].' | WhatsApp '.$o['phone'].' | '.cp_money((int)$o['cents']).' | Pedido '.$o['id']];$to=cp_settings()['NOTIFY_EMAIL']??'brunnaschamann@gmail.com';}
   if(!cp_mail($to,$m['subject'],$m['html'],$m['text']))throw new RuntimeException('Envio incompleto.');
   $db->prepare("UPDATE outbox SET state='sent',sent_at=? WHERE id=?")->execute([gmdate('c'),$r['id']]);$sent++;
  }catch(Throwable $e){$db->prepare("UPDATE outbox SET state='failed',available=? WHERE id=?")->execute([time()+min(3600,60*(2**(int)$r['attempts'])),$r['id']]);$failed++;error_log('Corpo Presente: e-mail pendente; confira SMTP no painel.');}
 }
 flock($lock,LOCK_UN);fclose($lock);return ['sent'=>$sent,'failed'=>$failed];
}

function cp_mail_diagnostic(Throwable $e): string {
 $cfg=cp_settings();$detail=$e->getMessage();
 foreach(['SMTP_PASS','MP_ACCESS_TOKEN','SETUP_KEY','APP_SECRET','SETUP_CODE_HASH'] as $key){$secret=$cfg[$key]??'';if(is_string($secret)&&$secret!=='')$detail=str_replace($secret,'[oculto]',$detail);}
 $detail=str_replace([cp_private(),__DIR__],['[pasta privada]','[api]'],$detail);
 $detail=preg_replace('/[\r\n\t]+/',' ',$detail)??'Falha no envio.';
 $low=strtolower($detail);$hint='Confira os dados técnicos abaixo antes de alterar a configuração.';
 if(str_contains($low,'authenticat')||str_contains($low,'535'))$hint='O servidor SMTP recusou a autenticação. O acesso ao webmail pode estar funcionando, mas confira o usuário completo e a senha da caixa na configuração SMTP.';
 elseif(str_contains($low,'certificate')||str_contains($low,'crypto')||str_contains($low,'verify failed'))$hint='A conexão segura falhou. Confira a extensão OpenSSL, o servidor e a criptografia SMTP da hospedagem.';
 elseif(str_contains($low,'connect')||str_contains($low,'timed out')||str_contains($low,'network')||str_contains($low,'resolve'))$hint='Não foi possível conectar ao SMTP. Isso pode ser um bloqueio de saída, problema de DNS ou configuração de servidor/porta. Leve o detalhe abaixo ao suporte da hospedagem.';
 elseif(str_contains($low,'recipient')||str_contains($low,'sender')||str_contains($low,'from address'))$hint='O SMTP recusou o remetente ou destinatário. Confira MAIL_FROM, NOTIFY_EMAIL e as permissões da caixa.';
 return 'Teste não concluído. '.$hint."\nDetalhe técnico: ".substr($detail,0,400)."\nServidor configurado: ".(string)($cfg['SMTP_HOST']??'não informado').' · porta '.(int)($cfg['SMTP_PORT']??465).' · '.(string)($cfg['SMTP_SECURE']??'ssl');
}

function cp_find_mailer(string $base): string {
 // Usa primeiro a pasta da integração que já existia antes da atualização.
 $candidates=['vendor/PHPMailer','cp-vendor/PHPMailer','vendor/phpmailer/phpmailer/src','vendor/PHPMailer/src','cp-vendor/PHPMailer/src','cp-vendor/src','PHPMailer/src','PHPMailer'];
 clearstatcache();
 foreach($candidates as $candidate){
  $dir=$base.'/'.$candidate;$ready=true;
  foreach(['Exception.php','PHPMailer.php','SMTP.php'] as $name)if(!is_readable($dir.'/'.$name)){$ready=false;break;}
  if($ready)return $dir;
 }
 throw new RuntimeException('Biblioteca de e-mail não localizada nesta instalação. Foram verificadas as pastas api/vendor/PHPMailer e api/cp-vendor/PHPMailer, incluindo formatos src. Confira se os arquivos estão dentro da pasta corpopresente/api usada por este painel, sem uma pasta extra criada ao extrair o ZIP.');
}
function cp_load_mailer(): void {
 if(class_exists('PHPMailer\\PHPMailer\\PHPMailer',false)&&class_exists('PHPMailer\\PHPMailer\\SMTP',false)&&class_exists('PHPMailer\\PHPMailer\\Exception',false))return;
 $dir=cp_find_mailer(__DIR__);
 require_once $dir.'/Exception.php';require_once $dir.'/PHPMailer.php';require_once $dir.'/SMTP.php';
}
