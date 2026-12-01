// Prettier の設定（public/js・public/css の自分たちの物。対象は tools/format/format.sh）。
// 今の書き方（.editorconfig の字下げ 4・LF・JS の一重の引用符・行末のセミコロンと , ）に合わせる。
export default {
    printWidth: 120,
    tabWidth: 4,
    useTabs: false,
    endOfLine: 'lf',
    semi: true,
    singleQuote: true,
    trailingComma: 'all',
    overrides: [
        {
            // CSS は今のまま二重の引用符（"Noto Sans JP"・[aria-disabled="true"]）。
            // tests/Guard/DesignSystemTest が [aria-disabled="true"] の字で規則を引く
            files: '*.css',
            options: { singleQuote: false },
        },
    ],
};
