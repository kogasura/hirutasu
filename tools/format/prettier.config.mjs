// Prettier の設定（public/js・public/css の自分たちの物。対象は tools/format/format.sh）。
// 今の書き方（.editorconfig の字下げ 4・JS の一重の引用符）に合わせる。LF・行末のセミコロンと , は Prettier の既定のまま。
export default {
    printWidth: 120,
    tabWidth: 4,
    singleQuote: true,
    overrides: [
        {
            // CSS は今のまま二重の引用符（"Noto Sans JP"・[aria-disabled="true"]）。
            // tests/Guard/DesignSystemTest が [aria-disabled="true"] の字で規則を引く
            files: '*.css',
            options: { singleQuote: false },
        },
    ],
};
