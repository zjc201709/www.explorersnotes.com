/**
 * 极简 CSS 压缩：去掉注释、多余空白，生成 public/assets/app.min.css
 * 用法：node build/minify-css.js
 * 说明：只处理本仓库自己的样式，遇到 @media / calc / 选择器组合都保持原语义。
 */
const fs = require('fs');
const path = require('path');

const root = path.resolve(__dirname, '..');
const src = path.join(root, 'public', 'assets', 'app.css');
const out = path.join(root, 'public', 'assets', 'app.min.css');

let css = fs.readFileSync(src, 'utf8');

// 1. 去注释（不处理引号内含 /* 的极端情况）
css = css.replace(/\/\*[\s\S]*?\*\//g, '');

// 2. 空白归一
css = css
  .replace(/\r\n?/g, '\n')
  .replace(/[ \t]+/g, ' ')
  .replace(/\s*\n\s*/g, '\n');

// 3. 去掉结构性空白（只动 {} ; 三个符号，避免误伤 content / calc / 伪类）
css = css
  .replace(/\s*\{\s*/g, '{')
  .replace(/\s*\}\s*/g, '}')
  .replace(/\s*;\s*/g, ';')
  .replace(/;\}/g, '}')
  .replace(/\n+/g, '')
  .trim();

fs.writeFileSync(out, css, 'utf8');

const before = fs.readFileSync(src, 'utf8');
console.log('源文件', (before.length / 1024).toFixed(1) + 'KB', '→', '压缩后', (css.length / 1024).toFixed(1) + 'KB');
console.log('校验：规则数 源', (before.match(/\{/g) || []).length, '/ 压缩后', (css.match(/\{/g) || []).length);