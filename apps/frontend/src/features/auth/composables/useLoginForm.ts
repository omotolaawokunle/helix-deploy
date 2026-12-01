import { useAuthStore } from "@/features/auth/stores/useAuthStore";
import type { LoginPayload } from "@/features/auth/types";
import { extractFieldErrors } from "@/lib/validation-errors";
import { toTypedSchema } from "@vee-validate/zod";
import { useForm } from "vee-validate";
import { ref } from "vue";
import { useRoute, useRouter } from "vue-router";
import { z } from "zod";

const loginSchema = toTypedSchema(
  z.object({
    email: z.string().email("Enter a valid email address"),
    password: z.string().min(1, "Password is required"),
  }),
);

export function useLoginForm() {
  const authStore = useAuthStore();
  const router = useRouter();
  const route = useRoute();
  const apiError = ref<string | null>(null);

  const form = useForm({
    validationSchema: loginSchema,
    initialValues: {
      email: "",
      password: "",
    },
  });

  async function submitLogin(values: LoginPayload): Promise<void> {
    apiError.value = null;

    try {
      await authStore.login(values);

      if (!authStore.isEmailVerified) {
        await router.push("/verify-email");
        return;
      }

      const requested = route.query.redirect;
      // Only same-app paths: "//evil.com" or "https://…" would leave the app.
      const redirect =
        typeof requested === "string" && requested.startsWith("/") && !requested.startsWith("//")
          ? requested
          : null;

      await router.push(redirect ?? "/dashboard");
    } catch (error: unknown) {
      const fieldErrors = extractFieldErrors(error);

      if (fieldErrors !== null) {
        form.setErrors(fieldErrors);
        return;
      }

      apiError.value = "Invalid email or password.";
    }
  }

  const onSubmit = form.handleSubmit(submitLogin);

  return {
    authStore,
    apiError,
    form,
    onSubmit,
    submitLogin,
  };
}
