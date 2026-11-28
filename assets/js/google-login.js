import { initializeApp, getApp, getApps } from 'https://www.gstatic.com/firebasejs/10.13.2/firebase-app.js';
import { getAuth, setPersistence, inMemoryPersistence, GoogleAuthProvider, signInWithPopup, signOut } from 'https://www.gstatic.com/firebasejs/10.13.2/firebase-auth.js';
import { firebaseConfig } from '../../public/assets/js/firebase-init.js?v=20261120_security';
const name = 'parking-google-signin';
const app = getApps().some(item => item.name === name) ? getApp(name) : initializeApp(firebaseConfig, name);
const auth = getAuth(app);
window.parkingGoogleToken = async function () {
    await setPersistence(auth, inMemoryPersistence);
    const provider = new GoogleAuthProvider();
    provider.setCustomParameters({prompt: 'select_account'});
    const result = await signInWithPopup(auth, provider);
    try { return await result.user.getIdToken(true); }
    finally { await signOut(auth); }
};
