const test = require('node:test'), assert = require('node:assert/strict'), fs = require('node:fs'), vm = require('node:vm');
function setup(fetcher) {
    let now = 100000;
    const element = () => ({hidden:false,value:'',dataset:{},listeners:{},setAttribute(){},focus(){this.focused=true;},addEventListener(name,fn){this.listeners[name]=fn;}});
    const ids = Object.fromEntries(['managementLoginForm','otpForm','authMessage','googleLogin','resendCode','verificationCode','restartLogin'].map(id => [id,element()]));
    const username = element(), password = element(); username.value = 'existing-admin'; password.value = 'A Strong Password 123!';
    ids.managementLoginForm.dataset.context = 'local'; ids.otpForm.hidden = true;
    ids.managementLoginForm.querySelector = selector => selector.includes('username') ? username : password;
    const calls = [], location = {href:'',reload(){this.reloaded=true;}};
    const context = {document:{getElementById:id=>ids[id]}, location, Date:{now:()=>now},
        window:{parkingGoogleToken:async()=> 'verified-google-fixture'},
        fetch:async (url,options)=>{calls.push({url,options,body:JSON.parse(options.body)}); return fetcher(url,options);}};
    vm.createContext(context); vm.runInContext(fs.readFileSync(require.resolve('../assets/js/management-login.js'),'utf8'),context);
    const settle = async () => {for(let i=0;i<30;i++)await Promise.resolve();};
    return {ids, username, password, calls, location, settle, advance(ms){now+=ms;}, click(id){return ids[id].listeners.click();}, submit(id){return ids[id].listeners.submit({preventDefault(){}});}};
}
const response = (body,status=200) => ({ok:status<400,json:async()=>body});
const pending = {ok:true,mfa_required:true,csrf_token:'otp-csrf',resend_after:60};
test('primary login clears the password and waits for email verification before navigation',async()=>{
    const h=setup(async()=>response(pending));h.submit('managementLoginForm');await h.settle();
    assert.equal(h.ids.managementLoginForm.hidden,true);assert.equal(h.ids.otpForm.hidden,false);assert.equal(h.password.value,'');assert.equal(h.location.href,'');
});
test('successful verification carries CSRF and routes temporary passwords to the change page',async()=>{
    const h=setup(async url=>response(url.endsWith('login.php')?pending:{ok:true,next:'security.php'}));
    h.submit('managementLoginForm');await h.settle();h.ids.verificationCode.value='123456';await h.submit('otpForm');
    assert.equal(h.calls[1].options.headers['X-CSRF-Token'],'otp-csrf');assert.equal(h.calls[1].body.code,'123456');assert.equal(h.location.href,'security.php');
});
test('wrong verification code cannot navigate or discard the retry form',async()=>{
    const h=setup(async url=>url.endsWith('login.php')?response(pending):response({ok:false,error:'Incorrect code'},401));
    h.submit('managementLoginForm');await h.settle();h.ids.verificationCode.value='000000';await h.submit('otpForm');
    assert.equal(h.location.href,'');assert.equal(h.ids.otpForm.hidden,false);assert.equal(h.ids.authMessage.textContent,'Incorrect code');
});
test('resend cooldown prevents repeated messages and a later resend uses CSRF',async()=>{
    const h=setup(async()=>response(pending));h.submit('managementLoginForm');await h.settle();await h.click('resendCode');
    assert.equal(h.calls.length,1);h.advance(61000);await h.click('resendCode');assert.equal(h.calls.length,2);assert.equal(h.calls[1].body.action,'resend');assert.equal(h.calls[1].options.headers['X-CSRF-Token'],'otp-csrf');
});
test('Google primary sign-in still enters email verification and sends no system password',async()=>{
    const h=setup(async()=>response(pending));h.click('googleLogin');await h.settle();
    assert.equal(h.calls[0].body.type,'google');assert.equal(h.calls[0].body.id_token,'verified-google-fixture');assert.equal(h.calls[0].body.password,undefined);assert.equal(h.ids.otpForm.hidden,false);assert.equal(h.location.href,'');
});
test('a legacy primary-login response cannot bypass the second step',async()=>{
    const h=setup(async()=>response({ok:true,data:{role:'admin'}}));h.submit('managementLoginForm');await h.settle();
    assert.equal(h.location.href,'');assert.match(h.ids.authMessage.textContent,/Email verification is required/);
});
