<?php
declare(strict_types=1);
require __DIR__.'/cp-core.php';
try {
 if(($_SERVER['REQUEST_METHOD']??'')!=='POST')cp_json(['error'=>'Método não permitido.'],405);
 $ref=$_GET['ref']??'';$token=$_GET['token']??'';
 if(!is_string($ref)||!is_string($token)||!preg_match('/^[a-f0-9]{32}$/D',$ref)||!hash_equals(cp_hook_token($ref),$token))cp_json(['error'=>'Notificação inválida.'],403);
 cp_order($ref);
 $raw=file_get_contents('php://input',false,null,0,16001);if(strlen($raw)>16000)cp_json(['error'=>'Notificação inválida.'],413);
 $body=json_decode($raw,true);$type=$body['type']??($_GET['topic']??'');
 if($type!=='payment')cp_json(['received'=>true]);
 $id=$body['data']['id']??($_GET['data_id']??($_GET['id']??''));
 if(!is_scalar($id)||!preg_match('/^[0-9]{1,25}$/D',(string)$id))cp_json(['error'=>'Pagamento inválido.'],400);
 $p=cp_api('GET','/v1/payments/'.rawurlencode((string)$id));
 if(($p['external_reference']??'')!==$ref)cp_json(['error'=>'Pagamento não corresponde ao pedido.'],403);
 cp_apply_payment($p);
 // O sucesso do pagamento não depende do SMTP; a fila mantém falhas para a tarefa agendada.
 @set_time_limit(80);cp_flush(2);cp_json(['received'=>true]);
}catch(Throwable $e){cp_json(['error'=>'Não foi possível confirmar a notificação.'],503);}
