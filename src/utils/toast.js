// Toast Notification System
let toastId = 0;

export const toast = (msg, type = 'info', dur = 3500) => {
  const icons = { 
    success: '✅', 
    error: '❌', 
    warning: '⚠️', 
    info: 'ℹ️' 
  };
  
  const container = document.getElementById('toast-container');
  if (!container) return;
  
  const id = `toast-${toastId++}`;
  const t = document.createElement('div');
  t.id = id;
  t.className = `toast ${type}`;
  // Built with DOM nodes and textContent, never innerHTML: messages often
  // carry server or user text (names, error messages), which must not run.
  const icon = document.createElement('span');
  icon.className = 'toast-icon';
  icon.textContent = icons[type] || 'ℹ️';
  const text = document.createElement('span');
  text.className = 'toast-msg';
  text.textContent = String(msg ?? '');
  const close = document.createElement('button');
  close.className = 'toast-close';
  close.textContent = '×';
  close.addEventListener('click', () => t.remove());
  t.append(icon, text, close);
  
  container.appendChild(t);
  
  setTimeout(() => {
    t.style.animation = 'slideOut .3s ease forwards';
    setTimeout(() => t.remove(), 300);
  }, dur);
};
