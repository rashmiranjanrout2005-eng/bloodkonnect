import type { CapacitorConfig } from "@capacitor/cli";

const config: CapacitorConfig = {
  appId: "org.bloodconnect.app",
  appName: "BloodConnect",
  webDir: "frontend",
  server: {
    androidScheme: "https"
  }
};

export default config;
