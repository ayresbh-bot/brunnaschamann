<?php
declare(strict_types=1);
ini_set('display_errors', '0');
function reply(array $body, int $status = 200): void {
 http_response_code($status); header('Content-Type: application/json; charset=utf-8'); header('Cache-Control: no-store');
 echo json_encode($body, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES); exit;
}
$private = dirname(__DIR__, 3) . '/brunna-private';
if (!is_file($private . '/config.php')) reply(['error'=>'Pagamentos em configuração. Entre em contato pelo WhatsApp.'],503);
$config = require $private . '/config.php';
if (!is_array($config)) reply(['error'=>'Configuração indisponível.'],503);
function mp(string $method, string $path, ?array $body = null): array {
 global $config;
 if (empty($config['MP_ACCESS_TOKEN'])) throw new RuntimeException('Token ausente');
 $ch = curl_init('https://api.mercadopago.com' . $path);
 $headers = ['Authorization: Bearer ' . $config['MP_ACCESS_TOKEN'], 'Content-Type: application/json'];
 curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER=>true,CURLOPT_TIMEOUT=>20,CURLOPT_CONNECTTIMEOUT=>8,CURLOPT_CUSTOMREQUEST=>$method,CURLOPT_HTTPHEADER=>$headers]);
 if ($body !== null) curl_setopt($ch,CURLOPT_POSTFIELDS,json_encode($body,JSON_UNESCAPED_UNICODE));
 $raw=curl_exec($ch); $code=(int)curl_getinfo($ch,CURLINFO_HTTP_CODE); curl_close($ch);
 if ($raw===false || $code<200 || $code>=300) throw new RuntimeException('Mercado Pago indisponível');
 $data=json_decode($raw,true);if(!is_array($data))throw new RuntimeException('Resposta inválida');return $data;
}
function send_notice(string $subject, string $message): bool {
 global $config;
 $GLOBALS['mail_error']='';
 $to=$config['NOTIFY_EMAIL']??'';$from=$config['MAIL_FROM']??'';
 if(!filter_var($to,FILTER_VALIDATE_EMAIL)||!filter_var($from,FILTER_VALIDATE_EMAIL)||strpbrk($to.$from,"\r\n")!==false){$GLOBALS['mail_error']='Confira MAIL_FROM e NOTIFY_EMAIL no config.php.';return false;}
 $host=$config['SMTP_HOST']??'';$user=$config['SMTP_USER']??'';$pass=$config['SMTP_PASS']??'';$port=(int)($config['SMTP_PORT']??465);$security=$config['SMTP_SECURE']??'ssl';
 if(!is_string($host)||$host===''||!is_string($user)||$user===''||!is_string($pass)||$pass===''){$GLOBALS['mail_error']='Faltam SMTP_HOST, SMTP_USER ou SMTP_PASS no config.php privado.';return false;}
 if(!in_array($security,['ssl','tls'],true)||!in_array($port,[465,587],true)){$GLOBALS['mail_error']='Use SSL na porta 465 ou STARTTLS na porta 587, conforme sua conta.';return false;}
 try{
  require_once __DIR__.'/vendor/PHPMailer/Exception.php';
  require_once __DIR__.'/vendor/PHPMailer/PHPMailer.php';
  require_once __DIR__.'/vendor/PHPMailer/SMTP.php';
  $mailer=new \PHPMailer\PHPMailer\PHPMailer(true);
  $mailer->isSMTP();$mailer->Host=$host;$mailer->Port=$port;$mailer->SMTPAuth=true;
  $mailer->Username=$user;$mailer->Password=$pass;
  $mailer->SMTPSecure=$security==='ssl'?\PHPMailer\PHPMailer\PHPMailer::ENCRYPTION_SMTPS:\PHPMailer\PHPMailer\PHPMailer::ENCRYPTION_STARTTLS;
  $mailer->Timeout=20;$mailer->SMTPDebug=0;$mailer->CharSet='UTF-8';
  $mailer->setFrom($from,'Brunna Schamann');$mailer->addAddress($to);
  $mailer->Subject=$subject;$mailer->Body=$message;$mailer->isHTML(false);
  return $mailer->send();
 }catch(\Throwable $e){
  $detail=strtolower($e->getMessage());
  if(strpos($detail,'authenticat')!==false)$GLOBALS['mail_error']='O SMTP recusou a autenticação. Confira o e-mail completo em SMTP_USER e a senha dessa caixa em SMTP_PASS.';
  elseif(strpos($detail,'connect')!==false)$GLOBALS['mail_error']='Não foi possível conectar ao SMTP. Confira servidor, porta e criptografia no painel da Hostinger.';
  elseif(strpos($detail,'recipient')!==false)$GLOBALS['mail_error']='O SMTP recusou o destinatário. Confira os limites e as permissões de envio da conta.';
  else $GLOBALS['mail_error']='O envio SMTP não foi concluído. Confira o remetente e a configuração da conta de e-mail.';
  return false;
 }
}

function order_file(string $ref): string {
 global $private;
 if(!preg_match('/^[a-f0-9]{32}$/D',$ref))throw new RuntimeException('Referência inválida');
 return $private.'/orders/'.$ref.'.json';
}
