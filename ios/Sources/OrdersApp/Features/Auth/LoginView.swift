import SwiftUI

struct LoginView: View {
    @Bindable var auth: AuthViewModel
    @State private var email = ""
    @State private var password = ""

    private var isLoading: Bool {
        if case .loading = auth.state { return true }
        return false
    }
    private var errorText: String? {
        if case .unauthenticated(let error) = auth.state { return error }
        return nil
    }

    var body: some View {
        VStack(spacing: 16) {
            if let errorText {
                Text(errorText).foregroundStyle(.red).multilineTextAlignment(.center)
            }
            TextField("Email", text: $email)
                .textContentType(.emailAddress).keyboardType(.emailAddress)
                .autocorrectionDisabled().textInputAutocapitalization(.never)
                .textFieldStyle(.roundedBorder)
            SecureField("Κωδικός", text: $password)
                .textFieldStyle(.roundedBorder)
            Button {
                Task { await auth.login(email: email.trimmingCharacters(in: .whitespaces), password: password) }
            } label: {
                if isLoading { ProgressView() } else { Text("Σύνδεση").frame(maxWidth: .infinity) }
            }
            .buttonStyle(.borderedProminent)
            .disabled(isLoading)
        }
        .padding(24)
    }
}
