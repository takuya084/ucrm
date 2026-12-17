// Match the complete source entry. A missing or ambiguous entry must never fall back to row zero.
export function pairFor(comparison, paper, index) {
  const point = comparison?.points?.[index]
  if (!point || !paper?.[2] || !point[1]?.length || !point[2]?.length) return null
  const matches = point[1].map(expected => paper[2].filter(row =>
    row.length === expected.length && row.every((cell,i) => cell === expected[i])))
  if (matches.some(rows => rows.length !== 1)) return null
  return {label:point[0], source:matches.flat(), record:point[2], fields:point[3]}
}

export const checks = {
  利用日数:'締めた日数と明細の利用日数が同じか確認します。',
  単位数:'日数と教材の単位設定、または条件表の合計単位と比べます。',
  '加算・減算':'対象なしの場合、追加や差し引きがないか確認します。',
  単位単価:'この教材だけの単価と比べます。',
  総費用額:'合計単位数に単価を掛けた金額と比べます。',
  保護者負担:'事例の負担条件と明細の負担額が同じか確認します。',
  国保連請求:'総費用額から保護者負担を引いた残りと比べます。',
}
