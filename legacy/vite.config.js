import { fileURLToPath, URL } from 'node:url'

import { defineConfig } from 'vite'
import vue from '@vitejs/plugin-vue'
import AutoImport from 'unplugin-auto-import/vite'
import Components from 'unplugin-vue-components/vite'
import { ElementPlusResolver } from 'unplugin-vue-components/resolvers'

// https://vitejs.dev/config/
export default defineConfig({
  plugins: [
    vue(),
    AutoImport({
      resolvers: [ElementPlusResolver()],
    }),
    Components({
      resolvers: [ElementPlusResolver()],
    })
  ],
  resolve: {
    alias: {
      '@': fileURLToPath(new URL('./src', import.meta.url))
    }
  },
  build: {
    // Legacy tooling lives in legacy/; the committed runtime bundle stays at the plugin root.
    outDir: fileURLToPath(new URL('../build', import.meta.url)),
    emptyOutDir: true,
    target: '',
    sourcemap: true,
    rollupOptions: {
      output: {
        assetFileNames: (assetInfo) => {
          console.log("Asset Info", assetInfo.name.split('.'));
          let nameSplit = assetInfo.name.split('.');
          let extType = nameSplit[1];
          if (/png|jpe?g|svg|gif|tiff|bmp|ico/i.test(extType)) {
            extType = 'img';
          }
          if (/css/i.test(extType)) {
            extType = 'css';
          }
          return `${extType}/[name][extname]`;
        },
        entryFileNames: 'js/[name].js',
      }
    }
  }
})
