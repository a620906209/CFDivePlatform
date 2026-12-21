<script setup>
import { onMounted } from 'vue'
import { useRouter } from 'vue-router'
import { useAuthStore } from '../stores/auth'
import api from '../api/axios'

const router = useRouter()
const auth   = useAuthStore()

onMounted(async () => {
  const code  = new URLSearchParams(window.location.hash.substring(1)).get('code')
  const nonce = sessionStorage.getItem('oauth_nonce')

  // nonce 只能用一次；代碼也不留在網址列與瀏覽器歷史
  sessionStorage.removeItem('oauth_nonce')
  history.replaceState({}, '', '/auth/callback')

  // 不接受網址直接帶 token：只有本分頁發起的登入（持有 nonce）才能換到 token
  if (!code || !nonce) {
    router.push('/login?error=oauth_failed')
    return
  }

  let token
  try {
    const res = await api.post('/auth/google/exchange', { code, nonce })
    token = res.data.data.token
  } catch {
    router.push('/login?error=oauth_failed')
    return
  }

  // 存 token 先，再拉 profile
  sessionStorage.setItem('token', token)
  try {
    const res = await api.get('/member/profile')
    auth.setAuth(res.data.data, token)
  } catch {
    auth.setAuth(null, token)
  }

  router.push('/courses')
})
</script>

<template>
  <main class="min-h-[80vh] flex items-center justify-center text-gray-400">
    正在完成登入，請稍候...
  </main>
</template>
