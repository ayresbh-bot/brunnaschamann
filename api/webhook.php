<?php
require __DIR__.'/common.php';
if(($_SERVER['REQUEST_METHOD']??'')!=='POST')reply(['error'=>'Método não permitido.'],405);
$ref=$_GET['ref']??'';$token=$_GET['token']??'';
if(!is_string($ref)||!is_string($token)||!preg_match('/^[a-f0-9]{32}$/D',$ref)||!preg_match('/^[a-f0-9]{64}$/D',$token))reply(['error'=>'Notificação inválida.'],403);
$file=order_file($ref);$handle=@fopen($file,'r+');if(!$handle)reply(['error'=>'Pedido não encontrado.'],404);
if(!flock($handle,LOCK_EX)){fclose($handle);reply(['error'=>'Tente novamente.'],503);}
$order=json_decode(stream_get_contents($handle),true);
if(!is_array($order)||!hash_equals($order['webhook_token']??'',$token)){fclose($handle);reply(['error'=>'Notificação inválida.'],403);}
if(!empty($order['notified'])){fclose($handle);reply(['received'=>true]);}
$raw=file_get_contents('php://input',false,null,0,10001);if(strlen($raw)>10000){fclose($handle);reply(['error'=>'Dados inválidos.'],413);}
$body=json_decode($raw,true);$type=$body['type']??($_GET['topic']??'');
if($type!=='payment'){fclose($handle);reply(['received'=>true]);}
$id=$body['data']['id']??($_GET['id']??'');
if(!is_scalar($id)||!preg_match('/^[0-9]{1,25}$/D',(string)$id)){fclose($handle);reply(['error'=>'Pagamento inválido.'],400);}
try {
 // Nunca confie no status recebido: consulte a API autenticada do Mercado Pago.
 $payment=mp('GET','/v1/payments/'.rawurlencode((string)$id));
 if(($payment['external_reference']??'')!==$ref){fclose($handle);reply(['error'=>'Pedido não corresponde ao pagamento.'],403);}
 if(($payment['status']??'')!=='approved'){fclose($handle);reply(['received'=>true]);}
 if(($payment['currency_id']??'')!=='BRL'||(int)round(((float)($payment['transaction_amount']??0))*100)!==(int)$order['total_cents']){fclose($handle);reply(['error'=>'Valor divergente.'],422);}
 $lines=["Nova compra aprovada no site Brunna Schamann","","Pedido: ".$ref,"Pagamento Mercado Pago: ".$id,"Aprovado em: ".($payment['date_approved']??''),""];
 foreach($order['items'] as $item)$lines[]=$item['quantity'].' x '.$item['title'].' — R$ '.number_format($item['unit_price']*$item['quantity'],2,',','.');
 $lines[]="";$lines[]='Total: R$ '.number_format($order['total_cents']/100,2,',','.');
 $payer=$payment['payer']??[];$name=trim(($payer['first_name']??'').' '.($payer['last_name']??''));
 if($name!=='')$lines[]='Cliente: '.$name;
 if(filter_var($payer['email']??'',FILTER_VALIDATE_EMAIL))$lines[]='E-mail do cliente: '.$payer['email'];
 $lines[]="";$lines[]='Confira o pagamento no painel do Mercado Pago.';
 if(!send_notice('Compra aprovada — Brunna Schamann',implode("\n",$lines)))throw new RuntimeException('Envio indisponível');
 $order['notified']=true;$order['payment_id']=(string)$id;$order['notified_at']=gmdate('c');
 rewind($handle);ftruncate($handle,0);if(fwrite($handle,json_encode($order))===false)throw new RuntimeException('Falha ao gravar');fflush($handle);fclose($handle);
 reply(['received'=>true]);
}catch(Throwable $e){if(is_resource($handle))fclose($handle);reply(['error'=>'Notificação não concluída. Tente novamente.'],503);}
