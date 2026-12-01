// رسومات المنتجات في public/illus، مع لون خلفية يناسب كل منتج.
const MAP: [string, string][] = [
  ['طماطم', 'tomato'], ['بندورة', 'tomato'], ['خيار', 'cucumber'], ['بطاطا', 'potato'], ['بطاطس', 'potato'],
  ['بصل', 'onion'], ['كوسا', 'zucchini'], ['باذنجان', 'eggplant'], ['فلفل', 'pepper'], ['جزر', 'carrot'],
  ['ليمون', 'lemon'], ['ثوم', 'garlic'], ['موز', 'banana'], ['تفاح', 'apple'], ['برتقال', 'orange'],
  ['عنب', 'grapes'], ['فراولة', 'strawberry'], ['بطيخ', 'watermelon'], ['مانجا', 'mango'], ['مانجو', 'mango'],
  ['نعناع', 'mint'], ['بقدونس', 'parsley'], ['خس', 'lettuce'],
];

const TINTS: Record<string, string> = {
  tomato: '#FDE8E4', cucumber: '#E3F3E5', potato: '#F3EADB', onion: '#F6E3EC', zucchini: '#E6F1DD',
  eggplant: '#EDE3F3', pepper: '#FDE6E3', carrot: '#FDEBD9', lemon: '#FDF6D6', garlic: '#F4F1EA',
  banana: '#FDF3D6', apple: '#FBE3E3', orange: '#FDEBD3', grapes: '#EFE4F5', strawberry: '#FCE4E7',
  watermelon: '#FCE6E8', mango: '#FDEED6', mint: '#E2F4E7', parsley: '#E3F2E4', lettuce: '#E8F5E1',
};

/** اسم الرسمة من اسم المنتج العربي، وإن لم يُعرف فرسمة عامة. */
export function illustrationFor(name: string): string {
  return MAP.find(([key]) => name.includes(key))?.[1] ?? 'lettuce';
}

export function illustrationUrl(name: string): string {
  return `/illus/${illustrationFor(name)}.svg`;
}

export function tintFor(name: string): string {
  return TINTS[illustrationFor(name)] ?? '#EEF2EC';
}
