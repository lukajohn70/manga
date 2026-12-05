import ProductDetailClient from './ProductDetailClient';

export function generateStaticParams() {
  return [{ id: 'index' }];
}

export default function ProductDetailPage() {
  return <ProductDetailClient />;
}
