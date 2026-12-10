// Test-only host for the purchase-order Service acceptance section (ADR 0149). Production mounts it inside the purchase-order detail screen.
import { createRoot } from "react-dom/client";
import { QueryClient, QueryClientProvider } from "@tanstack/react-query";
import { configureCoreApi } from "../../../../packages/core-api/src/mutator/fetch-client";
import { PurchaseOrderServiceAcceptanceSection } from "../../../../packages/core-ui/src/features/purchase-orders/purchase-order-service-acceptance-section";
import { useAuthStore } from "../../../../packages/core-ui/src/stores/auth-store";
import { AppearanceProvider } from "../../../../packages/core-ui/src/components/theme/appearance-provider";
configureCoreApi({ baseUrl: "/api" });
const duties = new URLSearchParams(location.search).get("duties") ?? "";
useAuthStore.setState({
  user: {
    id: 1,
    name: "Site manager",
    email: "site@example.test",
    must_change_password: false,
    permissions: duties === "" ? [] : duties.split(",").map((d) => `purchasing.service-acceptance.${d}`),
  },
});
createRoot(document.getElementById("root")!).render(
  <QueryClientProvider client={new QueryClient({ defaultOptions: { queries: { retry: false } } })}>
    <AppearanceProvider>
      <main className="p-4">
        <PurchaseOrderServiceAcceptanceSection orderId={42} isDraft={false} onChanged={() => {}} />
      </main>
    </AppearanceProvider>
  </QueryClientProvider>,
);
