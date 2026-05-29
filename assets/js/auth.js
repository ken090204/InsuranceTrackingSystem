/**
 * Authentication helpers for login, register, and dashboards.
 */

function showAlert(container, message, type = 'danger') {
  if (!container) return;
  const cls = type === 'success' ? 'alert-success' : (type === 'info' ? 'alert-info' : 'alert-danger');
  container.innerHTML = `<div class="alert ${cls}" role="alert">${message}</div>`;
}

function setLoading(btn, loading) {
  if (!btn) return;
  btn.disabled = loading;
  if (loading) {
    if (!btn.dataset.label) btn.dataset.label = btn.textContent;
    btn.textContent = 'Please wait...';
  } else {
    btn.textContent = btn.dataset.label || btn.textContent;
  }
}

async function requireAuth(role) {
  try {
    await API.init();
    const res = await API.get('/auth/me');
    const user = res.data.user;
    if (role && user.role !== role) {
      window.location.href = user.role === 'admin'
        ? '/InsuranceTrackingSystem/admin/dashboard.html'
        : '/InsuranceTrackingSystem/student/dashboard.html';
      return null;
    }
    return user;
  } catch {
    window.location.href = '/InsuranceTrackingSystem/login.html';
    return null;
  }
}

async function logout() {
  try {
    await API.init();
    await API.post('/auth/logout', {});
  } catch (_) { /* ignore */ }
  window.location.href = '/InsuranceTrackingSystem/login.html';
}
