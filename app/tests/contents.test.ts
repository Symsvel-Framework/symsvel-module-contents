import { describe, expect, it } from 'vitest';
import { moduleId } from '../src/lib/modules/contents';

describe('contents module', () => {
  it('exports its identifier', () => {
    expect(moduleId).toBe('contents');
  });
});
