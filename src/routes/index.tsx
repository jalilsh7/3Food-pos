import { createFileRoute } from "@tanstack/react-router";
import { GrillApp } from "@/features/pos/app";

// eslint-disable-next-line react-refresh/only-export-components
// eslint-disable-next-line react-refresh/only-export-components
export const Route = createFileRoute("/")({ component: Home });

function Home() {
  return <GrillApp />;
}
