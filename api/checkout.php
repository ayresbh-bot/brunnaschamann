<?php
require __DIR__.'/common.php';
if(($_SERVER['REQUEST_METHOD']??'')!=='POST')reply(['error'=>'Método não permitido.'],405);
$base='https://corpopresente.brunnaschamann.com';
if(!filter_var($base,FILTER_VALIDATE_URL)||parse_url($base,PHP_URL_SCHEME)!=='https'||str_contains($base,'SEU-DOMINIO'))reply(['error'=>'Configure o domínio do site antes de ativar os pagamentos.'],503);
if(isset($_SERVER['HTTP_ORIGIN'])&&$_SERVER['HTTP_ORIGIN']!==$base)reply(['error'=>'Origem inválida.'],403);
if(strpos($_SERVER['CONTENT_TYPE']??'','application/json')===false)reply(['error'=>'Formato inválido.'],415);
$raw=file_get_contents('php://input',false,null,0,10001);if(strlen($raw)>10000)reply(['error'=>'Solicitação muito grande.'],413);
$body=json_decode($raw,true);$items=$body['items']??null;
if(!is_array($items)||count($items)<1||count($items)>20)reply(['error'=>'Carrinho inválido.'],400);
$catalog=['dance-month'=>['Dança Feminina presencial — mensalidade',240],'dance-single'=>['Dança Feminina presencial — aula avulsa',70],'dance-online-month'=>['Dança Feminina online — mensalidade',111],'dance-online-single'=>['Dança Feminina online — aula avulsa',70],'mentoria'=>['Mentoria Movimente-SE — 10 semanas',1800],'jornada'=>['Jornada Detox Espiritual — 01/01/2027',297],'oracle'=>['Oráculo Detox Espiritual',97]];
$qty=[];foreach($items as $item){$id=$item['id']??null;if(!is_string($id)||!isset($catalog[$id])||($item['quantity']??null)!==1)reply(['error'=>'Produto inválido.'],400);$qty[$id]=($qty[$id]??0)+1;}
if(isset($qty['oracle']))reply(['error'=>'Combine o frete do oráculo pelo WhatsApp (51) 99432-1103 antes de pagar.'],422);
if(!filter_var($config['MAIL_FROM']??'',FILTER_VALIDATE_EMAIL))reply(['error'=>'Pagamentos em configuração. Entre em contato pelo WhatsApp.'],503);
try {
 $ref=bin2hex(random_bytes(16));$token=bin2hex(random_bytes(32));$mpitems=[];$total=0;
 foreach($qty as $id=>$quantity){$mpitems[]=['id'=>$id,'title'=>$catalog[$id][0],'quantity'=>$quantity,'currency_id'=>'BRL','unit_price'=>$catalog[$id][1]];$total+=$catalog[$id][1]*$quantity;}
 if(!is_dir($private.'/orders')&&!mkdir($private.'/orders',0700,true))throw new RuntimeException('Pasta de pedidos indisponível');
 $order=['reference'=>$ref,'webhook_token'=>$token,'items'=>$mpitems,'total_cents'=>$total*100,'created_at'=>gmdate('c'),'notified'=>false];
 $file=order_file($ref);if(file_put_contents($file,json_encode($order),LOCK_EX)===false)throw new RuntimeException('Não foi possível registrar pedido');chmod($file,0600);
 $preference=mp('POST','/checkout/preferences',['items'=>$mpitems,'external_reference'=>$ref,'notification_url'=>$base.'/api/webhook.php?ref='.$ref.'&token='.$token,'back_urls'=>['success'=>$base.'/resultado.html','failure'=>$base.'/resultado.html','pending'=>$base.'/resultado.html'],'auto_return'=>'approved','statement_descriptor'=>'BRUNNA SCHAMANN','payment_methods'=>['installments'=>12]]);
 $url=$preference['init_point']??'';$host=parse_url($url,PHP_URL_HOST);
 if(parse_url($url,PHP_URL_SCHEME)!=='https'||!is_string($host)||!preg_match('/(^|\.)mercadopago\.(com|com\.br)$/D',$host))throw new RuntimeException('Redirecionamento inválido');
 reply(['checkout_url'=>$url]);
}catch(Throwable $e){reply(['error'=>'Não foi possível iniciar o pagamento. Tente novamente ou entre em contato.'],502);}
