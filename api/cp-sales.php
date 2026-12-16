<?php
declare(strict_types=1);
require __DIR__.'/cp-core.php';
try {
 cp_session();cp_settings();cp_db();
 if(($_SERVER['REQUEST_METHOD']??'')!=='POST')cp_json(['error'=>'Método não permitido.'],405);
 cp_csrf();
 $raw=file_get_contents('php://input',false,null,0,24001);if(strlen($raw)>24000)cp_json(['error'=>'Solicitação muito grande.'],413);
 $body=json_decode($raw,true);if(!is_array($body))cp_json(['error'=>'Solicitação inválida.'],400);
 $action=$body['action']??'';
 if($action==='create'){
  cp_limit('cadastro',25,900);$id=$body['product']??'';if(!is_string($id))throw new InvalidArgumentException('Produto inválido.');$product=cp_product($id);$buyer=cp_buyer($body['buyer']??[]);
  // Mantém o mesmo pedido para a mesma pessoa e produto nesta sessão.
  $key=hash('sha256',$id.'|'.$buyer['email'].'|'.$buyer['phone']);$ref=$_SESSION['checkout_keys'][$key]??null;
  if($ref){$o=cp_order($ref);}else{
   $ref=bin2hex(random_bytes(16));$q=cp_db()->prepare('INSERT INTO orders(id,product,title,cents,name,email,phone,created) VALUES(?,?,?,?,?,?,?,?)');
   $q->execute([$ref,$id,$product['title'],$product['cents'],$buyer['name'],$buyer['email'],$buyer['phone'],gmdate('c')]);
   $_SESSION['orders'][$ref]=true;$_SESSION['checkout_keys'][$key]=$ref;$o=cp_order($ref);
  }
  cp_json(['order_id'=>$ref,'status'=>$o['status'],'payment_id'=>$o['payment_id']]);
 }
 if(!in_array($action,['pay','status'],true))cp_json(['error'=>'Ação inválida.'],400);
 $ref=$body['order_id']??'';if(!is_string($ref))throw new InvalidArgumentException('Pedido inválido.');$o=cp_owned($ref);session_write_close();
 if($action==='status'){
  cp_limit('status',120,900);$o=cp_reconcile($o);cp_json(['status'=>$o['status'],'label'=>cp_status($o['status']),'payment_id'=>$o['payment_id']]);
 }
 cp_limit('pagamento',30,900);
 $lock=fopen(cp_private().'/sales/'.$ref.'.lock','c');if(!$lock||!flock($lock,LOCK_EX))throw new RuntimeException('Tente novamente em instantes.');
 $o=cp_order($ref);
 if($o['payment_id'] && !in_array($o['status'],['rejected','cancelled'],true))cp_json(['payment_id'=>$o['payment_id'],'status'=>$o['status']]);
 if(in_array($o['status'],['approved','refunded','charged_back'],true))cp_json(['error'=>'Este pedido já possui um pagamento. Confira a situação no painel.'],409);
 $form=$body['formData']??null;if(!is_array($form))throw new InvalidArgumentException('Dados do pagamento inválidos.');
 $method=$form['payment_method_id']??'';if(!is_string($method)||!preg_match('/^[a-zA-Z0-9_]{1,60}$/D',$method))throw new InvalidArgumentException('Escolha um meio de pagamento.');
 $token=$form['token']??null;if($method!=='pix'&&(!is_string($token)||strlen($token)<10||strlen($token)>500))throw new InvalidArgumentException('Confira os dados do cartão.');
 $product=cp_product($o['product'],true);$installments=$form['installments']??1;
 if(!is_int($installments)&&!(is_string($installments)&&ctype_digit($installments)))throw new InvalidArgumentException('Parcelamento inválido.');
 $installments=(int)$installments;if($installments<1||$installments>$product['installments'])throw new InvalidArgumentException('Parcelamento fora das condições deste produto.');
 $payer=['email'=>$o['email']];
 $parts=explode(' ',$o['name'],2);$payer['first_name']=$parts[0];$payer['last_name']=$parts[1]??$parts[0];
 $doc=$form['payer']['identification']??null;
 if(is_array($doc)&&in_array($doc['type']??'',['CPF','CNPJ'],true)&&is_string($doc['number']??null)&&preg_match('/^[0-9.\/-]{11,18}$/D',$doc['number']))$payer['identification']=['type'=>$doc['type'],'number'=>preg_replace('/\D/','',$doc['number'])];
 $payload=['transaction_amount'=>$o['cents']/100,'description'=>$o['title'],'payment_method_id'=>$method,'payer'=>$payer,'external_reference'=>$ref,'notification_url'=>rtrim(cp_settings()['APP_URL'],'/').'/api/cp-webhook.php?ref='.$ref.'&token='.cp_hook_token($ref),'additional_info'=>['items'=>[['id'=>$o['product'],'title'=>$o['title'],'quantity'=>1,'unit_price'=>$o['cents']/100]]]];
 if($method!=='pix'){$payload['token']=$token;$payload['installments']=$installments;if(isset($form['issuer_id'])&&is_scalar($form['issuer_id'])&&preg_match('/^[0-9]{1,20}$/D',(string)$form['issuer_id']))$payload['issuer_id']=(string)$form['issuer_id'];}
 // Guarda apenas um hash, nunca o token do cartão nem o documento.
 $fingerprint=hash('sha256',json_encode($payload));$db=cp_db();$q=$db->prepare('SELECT * FROM attempts WHERE order_id=? AND fingerprint=?');$q->execute([$ref,$fingerprint]);$attempt=$q->fetch();
 if(!$attempt){
  $q=$db->prepare("SELECT COUNT(*) FROM attempts WHERE order_id=? AND state='unknown'");$q->execute([$ref]);
  if((int)$q->fetchColumn()>0){$o=cp_reconcile($o);if($o['payment_id'])cp_json(['payment_id'=>$o['payment_id'],'status'=>$o['status']]);cp_json(['error'=>'Há uma tentativa em verificação. Aguarde e use “Verificar pagamento” antes de iniciar outra.'],409);}
  $uuid=bin2hex(random_bytes(16));$db->prepare("INSERT INTO attempts(id,order_id,fingerprint,state,created) VALUES(?,?,?,'unknown',?)")->execute([$uuid,$ref,$fingerprint,gmdate('c')]);$attempt=['id'=>$uuid];
 }
 if(!empty($attempt['payment_id']))cp_json(['payment_id'=>$attempt['payment_id'],'status'=>$attempt['state']]);
 try{$payment=cp_api('POST','/v1/payments',$payload,$attempt['id']);}
 catch(CpProviderException $e){if($e->definitive)$db->prepare("UPDATE attempts SET state='invalid' WHERE id=?")->execute([$attempt['id']]);throw $e;}
 $o=cp_apply_payment($payment);
 $db->prepare('UPDATE attempts SET payment_id=?,state=? WHERE id=?')->execute([$o['payment_id'],$o['status'],$attempt['id']]);
 cp_json(['payment_id'=>$o['payment_id'],'status'=>$o['status']]);
}catch(InvalidArgumentException $e){cp_json(['error'=>$e->getMessage()],422);}catch(Throwable $e){cp_json(['error'=>$e instanceof RuntimeException?$e->getMessage():'Não foi possível concluir. Fale pelo WhatsApp para verificarmos.'],503);}
