import { BrowserRouter, Navigate, Route, Routes } from 'react-router-dom'
import { AuthProvider } from './app/AuthProvider.jsx'
import RequireRole from './app/RequireRole.jsx'
import DashboardLayout from './layouts/DashboardLayout.jsx'
import { LoginPage, RegisterChoicePage, LandlordRegistrationPage, TenantRegistrationPage, ForcePasswordChangePage, ForgotPasswordPage, ResetPasswordPage, RequestLandlordReactivationPage, ReactivateLandlordPage } from './pages/AuthPages.jsx'
import { AdministratorDashboard, LandlordDashboard, TenantDashboard } from './pages/DashboardPages.jsx'
import { RoomsPage, RentalsPage, PaymentReportPage, TenantRequirementsPage, TenantPaymentsPage, TenantRentalPage, TenantAdvancePage, TenantDepositPage, ConcernsPage, NotificationsPage, AnnouncementsPage, CalendarPage, ReportsPage, TrashPage, ProfilePage } from './pages/CorePages.jsx'
import { AdminUsersPage, AdminPermissionsPage, AdminActivityPage, AdminDatabaseBackupsPage, AdminSettingsPage, AdminAnnouncementsPage } from './pages/AdminPages.jsx'
import ToastHost from './components/ui/ToastHost.jsx'
import TenantPaymentHistoryPage from './pages/TenantPaymentHistoryPage.jsx'

export default function App() {
  return <BrowserRouter><AuthProvider><ToastHost /><Routes>
    <Route path="/" element={<Navigate to="/login" replace />} />
    <Route path="/login" element={<LoginPage />} />
    <Route path="/forgot-password" element={<ForgotPasswordPage />} />
    <Route path="/reset-password" element={<ResetPasswordPage />} />
    <Route path="/reactivate-account" element={<ReactivateLandlordPage />} />
    <Route path="/request-reactivation" element={<RequestLandlordReactivationPage />} />
    <Route path="/change-password" element={<ForcePasswordChangePage />} />
    <Route path="/login/:legacyPortal" element={<Navigate to="/login" replace />} />
    <Route path="/admin/login" element={<Navigate to="/login" replace />} />
    <Route path="/register" element={<RegisterChoicePage />} />
    <Route path="/register/landlord" element={<LandlordRegistrationPage />} />
    <Route path="/register/tenant" element={<TenantRegistrationPage />} />
    <Route path="/admin" element={<RequireRole role="administrator" />}><Route element={<DashboardLayout role="administrator" />}>
      <Route index element={<AdministratorDashboard />} /><Route path="users" element={<AdminUsersPage />} /><Route path="permissions" element={<AdminPermissionsPage />} /><Route path="activity" element={<AdminActivityPage />} /><Route path="database-backups" element={<AdminDatabaseBackupsPage />} /><Route path="settings" element={<AdminSettingsPage />} /><Route path="announcements" element={<AdminAnnouncementsPage />} />
      <Route path="landlords" element={<Navigate to="/admin/users?role=landlord" replace />} /><Route path="tenants" element={<Navigate to="/admin/users?role=tenant" replace />} /><Route path="active-landlords" element={<Navigate to="/admin/users?role=landlord&status=active" replace />} /><Route path="inactive-landlords" element={<Navigate to="/admin/users?role=landlord&status=inactivity" replace />} /><Route path="test-mode" element={<Navigate to="/admin/settings#inactivity-test-mode" replace />} />
    </Route></Route>
    <Route path="/landlord" element={<RequireRole role="landlord" />}><Route element={<DashboardLayout role="landlord" />}>
      <Route index element={<LandlordDashboard />} /><Route path="rooms" element={<RoomsPage />} /><Route path="tenants" element={<RentalsPage />} /><Route path="requirements" element={<TenantRequirementsPage />} /><Route path="move-in-out" element={<Navigate to="/landlord/tenants" replace />} /><Route path="payment-report" element={<PaymentReportPage />} /><Route path="calendar" element={<CalendarPage />} /><Route path="announcements" element={<AnnouncementsPage />} /><Route path="concerns" element={<ConcernsPage />} /><Route path="records" element={<ReportsPage />} /><Route path="reports" element={<Navigate to="/landlord/records" replace />} /><Route path="trash" element={<TrashPage />} /><Route path="profile" element={<ProfilePage />} /><Route path="notifications" element={<NotificationsPage />} />
    </Route></Route>
    <Route path="/tenant" element={<RequireRole role="tenant" />}><Route element={<DashboardLayout role="tenant" />}>
      <Route index element={<TenantDashboard />} /><Route path="rental" element={<TenantRentalPage />} /><Route path="payments" element={<TenantPaymentsPage />} /><Route path="payment-history" element={<TenantPaymentHistoryPage />} /><Route path="advance" element={<TenantAdvancePage />} /><Route path="security-deposit" element={<TenantDepositPage />} /><Route path="announcements" element={<AnnouncementsPage tenant />} /><Route path="concerns" element={<ConcernsPage tenant />} /><Route path="notifications" element={<NotificationsPage />} /><Route path="profile" element={<ProfilePage />} />
    </Route></Route>
    <Route path="*" element={<Navigate to="/" replace />} />
  </Routes></AuthProvider></BrowserRouter>
}
