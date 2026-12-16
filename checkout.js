'use strict';
(() => {
 const settings=JSON.parse(document.getElementById('checkout-settings').textContent);
 const form=document.getElementById('buyer-form'),message=document.getElementById('message'),step=document.getElementById('payment-step'),confirmBox=document.getElementById('confirmed'),check=document.getElementById('check-status');
 let orderId,mp,builder,paymentBrick,statusBrick,busy=false,pollTimer,polls=0;
 function show(text,error=false){message.textContent=text;message.classList.toggle('error',error);}
 async function api(action,body={}){const controller=new AbortController();const timer=setTimeout(()=>controller.abort(),40000);try{const r=await fetch('api/cp-sales.php',{method:'POST',headers:{'Content-Type':'application/json','X-CSRF-Token':settings.csrf},body:JSON.stringify({action,...body}),signal:controller.signal});let data;try{data=await r.json();}catch(_){throw new Error('O servidor não retornou uma resposta válida. Fale com Brunna para verificar.');}if(!r.ok)throw new Error(data.error||'Não foi possível concluir.');return data;}catch(e){if(e.name==='AbortError')throw new Error('A conexão demorou. Use “Verificar pagamento” antes de tentar novamente.');throw e;}finally{clearTimeout(timer);}}
 async function showStatus(data){
  if(data.status==='approved'){
   clearTimeout(pollTimer);show('Pagamento aprovado.');document.getElementById('step-title').textContent='Sua inscrição está confirmada';
   confirmBox.textContent='Obrigada pela confiança! A confirmação será enviada ao e-mail informado. Confira também o spam. Se não receber, fale comigo pelo WhatsApp.';confirmBox.hidden=false;
   check.hidden=true;if(paymentBrick){await paymentBrick.unmount();paymentBrick=null;}return;
  }
  show(data.status==='rejected'?'O pagamento foi recusado. Você pode conferir os dados e tentar novamente.':(data.label||'Pagamento aguardando confirmação.'));
  if(data.payment_id&&data.status!=='rejected'&&data.status!=='cancelled'&&!statusBrick){
   if(paymentBrick){await paymentBrick.unmount();paymentBrick=null;}
   statusBrick=await builder.create('statusScreen','status-brick',{initialization:{paymentId:String(data.payment_id)},callbacks:{onReady(){},onError(){show('Confira a situação usando “Verificar pagamento”.',true);}}});
  }
  check.hidden=false;
  if(['pending','in_process','authorized','created','unknown'].includes(data.status)&&polls++<60){clearTimeout(pollTimer);pollTimer=setTimeout(()=>refresh(false),15000);}
 }
 async function refresh(manual=true){if(busy)return;busy=true;check.disabled=true;try{const d=await api('status',{order_id:orderId});await showStatus(d);}catch(e){if(manual)show(e.message,true);}finally{busy=false;check.disabled=false;}}
 check.addEventListener('click',()=>refresh());
 form.addEventListener('submit',async event=>{
  event.preventDefault();if(busy)return;busy=true;const button=form.querySelector('button');button.disabled=true;show('Preparando seu pagamento…');
  try{
   if(typeof MercadoPago!=='function')throw new Error('Não foi possível carregar o Mercado Pago. Atualize a página ou tente outro navegador.');
   const f=new FormData(form),buyer={name:f.get('name').trim(),email:f.get('email').trim(),phone:f.get('phone').trim()};
   const data=await api('create',{product:settings.product,buyer});orderId=data.order_id;mp=new MercadoPago(settings.publicKey,{locale:'pt-BR'});builder=mp.bricks();
   form.hidden=true;step.hidden=false;check.hidden=false;document.getElementById('step-title').textContent='Escolha como pagar';document.getElementById('buyer-summary').textContent=buyer.name+' · '+buyer.email+' · '+buyer.phone;
   if(data.payment_id||data.status==='approved'){await showStatus(data);return;}
   paymentBrick=await builder.create('payment','payment-brick',{
    initialization:{amount:settings.amount,payer:{email:buyer.email}},
    customization:{visual:{style:{theme:'default'}},paymentMethods:{creditCard:'all',bankTransfer:'all',maxInstallments:settings.installments}},
    callbacks:{onReady(){show('');},onError(){show('O Mercado Pago não carregou o formulário. Atualize a página; se já tentou pagar, verifique primeiro a situação do pedido.',true);},
     onSubmit:async({formData})=>{
      if(busy)throw new Error('Aguarde a tentativa atual.');busy=true;show('Processando com o Mercado Pago…');
      let result;
      try{result=await api('pay',{order_id:orderId,formData});}
      catch(e){show(e.message,true);check.hidden=false;throw e;}
      finally{busy=false;}
      // Aguarda o callback encerrar antes de desmontar o formulário do provedor.
      setTimeout(()=>showStatus(result).catch(()=>show('Use “Verificar pagamento” para acompanhar.',true)),0);
     }}
   });
  }catch(e){show(e.message,true);if(!orderId){form.hidden=false;step.hidden=true;}}
  finally{busy=false;button.disabled=false;}
 });
 window.addEventListener('pagehide',()=>{clearTimeout(pollTimer);if(paymentBrick)paymentBrick.unmount();if(statusBrick)statusBrick.unmount();});
})();
