// The project uses a TypeScript Vite shell, while the chat component is
// intentionally plain JSX as requested. Keeping the route page as a tiny
// TSX wrapper avoids changing App.tsx or the route structure.
// @ts-expect-error JSX component intentionally has no TypeScript declaration.
import ChatAgent from "../components/ChatAgent.jsx";

export default function AskData() {
  return <ChatAgent />;
}
