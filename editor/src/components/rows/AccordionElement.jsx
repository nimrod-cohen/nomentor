import { buildStyle } from '../../utils';
import { resolveColor } from '../ColorSelector';

/**
 * Canvas preview of the collapsible Q&A. Answers stay visible here (dimmed) so
 * the content can be read while editing; on the page they start collapsed.
 */
export function AccordionElement({ element }) {
  const { items, questionColor, answerColor, dividerColor, openFirst } = element.props;
  const style = { ...buildStyle(element.props), width: '100%' };
  const id = element.props.anchorId || element.id;
  const line = resolveColor(dividerColor) || 'rgba(0,0,0,.12)';

  return (
    <div id={id} style={style}>
      {(items || []).map((item, i) => (
        <div key={item.id || i} style={{ borderBottom: `1px solid ${line}` }}>
          <div style={{ display: 'flex', alignItems: 'center', justifyContent: 'space-between', gap: 16, padding: '18px 2px', fontWeight: 700, color: resolveColor(questionColor) || 'inherit' }}>
            <span dangerouslySetInnerHTML={{ __html: item.question || '' }} />
            <svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" style={{ flexShrink: 0 }}><path d="m6 9 6 6 6-6"/></svg>
          </div>
          <div style={{ padding: '0 2px 20px', lineHeight: 1.7, color: resolveColor(answerColor) || 'inherit', opacity: openFirst && i === 0 ? 1 : 0.55 }}
            dangerouslySetInnerHTML={{ __html: item.answer || '' }} />
        </div>
      ))}
    </div>
  );
}
