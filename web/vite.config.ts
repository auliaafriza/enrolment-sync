import react from '@vitejs/plugin-react';
import { defineConfig, loadEnv } from 'vite';

export default defineConfig(({ mode }) => ({
  plugins: [react()],
  server: {
    proxy: { '/api': loadEnv(mode, '.', '').API_URL || 'http://localhost:8000' },
  },
}));
