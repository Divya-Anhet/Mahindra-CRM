// Only translate fixed intake copy. Never modify field values, signed URLs,
// names, catalogue data or the approved consent notice.
(() => {
    const picker = document.getElementById('driver-language');
    if (!picker) return;
    const translations = {
        "I am the registered owner or have their permission. I allow CAI Mahindra to send this registration number to :provider to retrieve vehicle details for this enquiry.": {
            ta: "நான் பதிவு செய்யப்பட்ட உரிமையாளர் அல்லது அவரின் அனுமதி பெற்றுள்ளேன். இந்த விசாரணைக்கான வாகன விவரங்களைப் பெற, இந்தப் பதிவு எண்ணை :provider நிறுவனத்திற்கு அனுப்ப CAI Mahindra-வை அனுமதிக்கிறேன்.",
            kn: "ನಾನು ನೋಂದಾಯಿತ ಮಾಲೀಕ ಅಥವಾ ಅವರ ಅನುಮತಿ ಪಡೆದಿದ್ದೇನೆ. ಈ ವಿಚಾರಣೆಗೆ ವಾಹನದ ವಿವರಗಳನ್ನು ಪಡೆಯಲು ನೋಂದಣಿ ಸಂಖ್ಯೆಯನ್ನು :provider ಗೆ ಕಳುಹಿಸಲು CAI Mahindra ಗೆ ಅನುಮತಿ ನೀಡುತ್ತೇನೆ.",
            hi: "मैं पंजीकृत मालिक हूँ या मेरे पास उनकी अनुमति है। इस पूछताछ के लिए वाहन की जानकारी प्राप्त करने हेतु मैं CAI Mahindra को पंजीकरण नंबर :provider को भेजने की अनुमति देता/देती हूँ।"
        },
        "The consent wording changed. Reopen the form and review it again.": {
            ta: "ஒப்புதல் உரை மாறிவிட்டது. படிவத்தை மீண்டும் திறந்து படிக்கவும்.",
            kn: "ಸಮ್ಮತಿಯ ಪಠ್ಯ ಬದಲಾಗಿದೆ. ಫಾರ್ಮ್ ಅನ್ನು ಮತ್ತೆ ತೆರೆದು ಓದಿ.",
            hi: "सहमति की सूचना बदल गई है। फ़ॉर्म फिर खोलकर उसे पढ़ें।"
        },
    "Vehicle owner": {
        "ta": "வாகன உரிமையாளர்",
        "kn": "ವಾಹನ ಮಾಲೀಕ",
        "hi": "वाहन मालिक"
    },
    "Driver": {
        "ta": "ஓட்டுநர்",
        "kn": "ಚಾಲಕ",
        "hi": "चालक"
    },
    "Petrol + CNG": {
        "ta": "பெட்ரோல் + CNG",
        "kn": "ಪೆಟ್ರೋಲ್ + CNG",
        "hi": "पेट्रोल + CNG"
    },
    "Diesel": {
        "ta": "டீசல்",
        "kn": "ಡೀಸೆಲ್",
        "hi": "डीज़ल"
    },
    "Electric Vehicle (EV)": {
        "ta": "மின்சார வாகனம்",
        "kn": "ವಿದ್ಯುತ್ ವಾಹನ",
        "hi": "इलेक्ट्रिक वाहन"
    },
    "Passenger": {
        "ta": "பயணிகள்",
        "kn": "ಪ್ರಯಾಣಿಕ",
        "hi": "यात्री"
    },
    "Cargo": {
        "ta": "சரக்கு",
        "kn": "ಸರಕು",
        "hi": "मालवाहक"
    },
    "As It Is (Stock)": {
        "ta": "மாற்றமில்லாதது",
        "kn": "ಬದಲಾವಣೆ ಇಲ್ಲ",
        "hi": "बिना बदलाव"
    },
    "Modified": {
        "ta": "மாற்றப்பட்டது",
        "kn": "ಮಾರ್ಪಡಿಸಲಾಗಿದೆ",
        "hi": "संशोधित"
    },
    "Exchange": {
        "ta": "பழைய வாகன மாற்றம்",
        "kn": "ವಾಹನ ವಿನಿಮಯ",
        "hi": "एक्सचेंज"
    },
    "Buy New": {
        "ta": "புதியது வாங்க",
        "kn": "ಹೊಸದು ಕೊಳ್ಳಿ",
        "hi": "नया खरीदें"
    },
    "Finance assistance": {
        "ta": "நிதி உதவி",
        "kn": "ಹಣಕಾಸು ಸಹಾಯ",
        "hi": "वित्तीय सहायता"
    },
    "Cash in Hand": {
        "ta": "ரொக்கம்",
        "kn": "ನಗದು",
        "hi": "नकद"
    },
    "Driver age": {
        "ta": "ஓட்டுநர் வயது",
        "kn": "ಚಾಲಕನ ವಯಸ್ಸು",
        "hi": "चालक की उम्र"
    },
    "Driver age range": {
        "ta": "ஓட்டுநரின் வயது வரம்பு",
        "kn": "ಚಾಲಕರ ವಯಸ್ಸಿನ ಶ್ರೇಣಿ",
        "hi": "चालक की आयु सीमा"
    },
    "Select an age range (optional)": {
        "ta": "வயது வரம்பைத் தேர்வுசெய்க (விருப்பத்தேர்வு)",
        "kn": "ವಯಸ್ಸಿನ ಶ್ರೇಣಿಯನ್ನು ಆಯ್ಕೆಮಾಡಿ (ಐಚ್ಛಿಕ)",
        "hi": "आयु सीमा चुनें (वैकल्पिक)"
    },
    "Under 18": {
        "ta": "18 வயதுக்குக் கீழ்",
        "kn": "18 ವರ್ಷಕ್ಕಿಂತ ಕಡಿಮೆ",
        "hi": "18 वर्ष से कम"
    },
    "Owner or driver": {
        "ta": "உரிமையாளர் அல்லது ஓட்டுநர்",
        "kn": "ಮಾಲೀಕ ಅಥವಾ ಚಾಲಕ",
        "hi": "मालिक या चालक"
    },
    "Vehicle registration number": {
        "ta": "வாகனப் பதிவு எண்",
        "kn": "ವಾಹನ ನೋಂದಣಿ ಸಂಖ್ಯೆ",
        "hi": "वाहन पंजीकरण नंबर"
    },
    "Current vehicle brand": {
        "ta": "தற்போதைய வாகன பிராண்ட்",
        "kn": "ಈಗಿನ ವಾಹನದ ಬ್ರ್ಯಾಂಡ್",
        "hi": "मौजूदा वाहन का ब्रांड"
    },
    "Engine / fuel type": {
        "ta": "எஞ்சின் / எரிபொருள்",
        "kn": "ಎಂಜಿನ್ / ಇಂಧನ",
        "hi": "इंजन / ईंधन"
    },
    "Existing vehicle age (years)": {
        "ta": "வாகன வயது (ஆண்டுகள்)",
        "kn": "ವಾಹನದ ವಯಸ್ಸು (ವರ್ಷ)",
        "hi": "वाहन की आयु (वर्ष)"
    },
    "Usage": {
        "ta": "பயன்பாடு",
        "kn": "ಬಳಕೆ",
        "hi": "उपयोग"
    },
    "Vehicle condition": {
        "ta": "வாகன நிலை",
        "kn": "ವಾಹನದ ಸ್ಥಿತಿ",
        "hi": "वाहन की स्थिति"
    },
    "Purchase preference": {
        "ta": "வாங்கும் விருப்பம்",
        "kn": "ಖರೀದಿ ಆಯ್ಕೆ",
        "hi": "खरीद की पसंद"
    },
    "Payment preference": {
        "ta": "பணம் செலுத்தும் முறை",
        "kn": "ಪಾವತಿ ಆಯ್ಕೆ",
        "hi": "भुगतान का तरीका"
    },
    "Auto Stand": {
        "ta": "ஆட்டோ நிறுத்தம்",
        "kn": "ಆಟೋ ನಿಲ್ದಾಣ",
        "hi": "ऑटो स्टैंड"
    },
    "Language": {
        "ta": "மொழி",
        "kn": "ಭಾಷೆ",
        "hi": "भाषा"
    },
    "Choose your language": {
        "ta": "உங்கள் மொழியைத் தேர்ந்தெடுக்கவும்",
        "kn": "ನಿಮ್ಮ ಭಾಷೆ ಆಯ್ಕೆ ಮಾಡಿ",
        "hi": "अपनी भाषा चुनें"
    },
    "WhatsApp updates depend on approved content in your language. Review the original consent notice below.": {
        "ta": "உங்கள் மொழியில் அங்கீகரிக்கப்பட்ட உள்ளடக்கம் இருந்தால் WhatsApp தகவல்கள் வரும். கீழே உள்ள அசல் ஒப்புதல் அறிவிப்பைப் படிக்கவும்.",
        "kn": "ನಿಮ್ಮ ಭಾಷೆಯಲ್ಲಿ ಅನುಮೋದಿತ ವಿಷಯ ಇದ್ದರೆ WhatsApp ಮಾಹಿತಿ ಬರುತ್ತದೆ. ಕೆಳಗಿನ ಮೂಲ ಒಪ್ಪಿಗೆ ಸೂಚನೆ ಓದಿ.",
        "hi": "आपकी भाषा में स्वीकृत सामग्री उपलब्ध होने पर WhatsApp संदेश मिलेंगे। नीचे मूल सहमति सूचना पढ़ें।"
    },
    "Mahindra UDO details": {
        "ta": "Mahindra UDO விவரங்கள்",
        "kn": "Mahindra UDO ವಿವರಗಳು",
        "hi": "Mahindra UDO की जानकारी"
    },
    "Your full name": {
        "ta": "உங்கள் முழுப் பெயர்",
        "kn": "ನಿಮ್ಮ ಪೂರ್ಣ ಹೆಸರು",
        "hi": "आपका पूरा नाम"
    },
    "Full name": {
        "ta": "முழுப் பெயர்",
        "kn": "ಪೂರ್ಣ ಹೆಸರು",
        "hi": "पूरा नाम"
    },
    "WhatsApp mobile number": {
        "ta": "WhatsApp மொபைல் எண்",
        "kn": "WhatsApp ಮೊಬೈಲ್ ಸಂಖ್ಯೆ",
        "hi": "WhatsApp मोबाइल नंबर"
    },
    "Enter your 10-digit Indian mobile number or include +91.": {
        "ta": "10 இலக்க இந்திய மொபைல் எண்ணை உள்ளிடவும். +91 சேர்க்கலாம்.",
        "kn": "10 ಅಂಕಿಯ ಭಾರತೀಯ ಮೊಬೈಲ್ ಸಂಖ್ಯೆ ನಮೂದಿಸಿ. +91 ಸೇರಿಸಬಹುದು.",
        "hi": "अपना 10 अंकों का भारतीय मोबाइल नंबर डालें। +91 भी जोड़ सकते हैं।"
    },
    "This stand is set by the QR code.": {
        "ta": "இந்த நிறுத்தம் QR குறியீட்டால் தேர்வானது.",
        "kn": "ಈ ನಿಲ್ದಾಣವನ್ನು QR ಕೋಡ್ ನಿಗದಿಪಡಿಸಿದೆ.",
        "hi": "यह स्टैंड QR कोड से तय हुआ है।"
    },
    "Choose your stand if you know it.": {
        "ta": "உங்கள் நிறுத்தம் தெரிந்தால் தேர்ந்தெடுக்கவும்.",
        "kn": "ನಿಮ್ಮ ನಿಲ್ದಾಣ ತಿಳಿದಿದ್ದರೆ ಆರಿಸಿ.",
        "hi": "अपना स्टैंड पता हो तो चुनें।"
    },
    "Select an Auto Stand (optional)": {
        "ta": "ஆட்டோ நிறுத்தம் (விருப்பம்)",
        "kn": "ಆಟೋ ನಿಲ್ದಾಣ ಆರಿಸಿ (ಐಚ್ಛಿಕ)",
        "hi": "ऑटो स्टैंड चुनें (वैकल्पिक)"
    },
    "Driver and existing vehicle": {
        "ta": "ஓட்டுநர் மற்றும் தற்போதைய வாகனம்",
        "kn": "ಚಾಲಕ ಮತ್ತು ಪ್ರಸ್ತುತ ವಾಹನ",
        "hi": "चालक और मौजूदा वाहन"
    },
    "Select an option": {
        "ta": "ஒன்றைத் தேர்வுசெய்க",
        "kn": "ಒಂದನ್ನು ಆರಿಸಿ",
        "hi": "एक विकल्प चुनें"
    },
    "Other (specify)": {
        "ta": "மற்றவை (குறிப்பிடவும்)",
        "kn": "ಇತರೆ (ತಿಳಿಸಿ)",
        "hi": "अन्य (बताएँ)"
    },
    "Specify vehicle brand": {
        "ta": "வாகன பிராண்டைக் குறிப்பிடவும்",
        "kn": "ವಾಹನದ ಬ್ರ್ಯಾಂಡ್ ತಿಳಿಸಿ",
        "hi": "वाहन का ब्रांड बताएँ"
    },
    "Scan vehicle registration plate": {
        "ta": "வாகன எண் பலகையை ஸ்கேன் செய்யவும்",
        "kn": "ವಾಹನದ ನಂಬರ್ ಪ್ಲೇಟ್ ಸ್ಕ್ಯಾನ್ ಮಾಡಿ",
        "hi": "वाहन की नंबर प्लेट स्कैन करें"
    },
    "Read plate": {
        "ta": "எண் பலகையைப் படிக்கவும்",
        "kn": "ನಂಬರ್ ಪ್ಲೇಟ್ ಓದಿ",
        "hi": "नंबर प्लेट पढ़ें"
    },
    "Look up vehicle details": {
        "ta": "வாகன விவரங்களைத் தேடவும்",
        "kn": "ವಾಹನದ ವಿವರ ಹುಡುಕಿ",
        "hi": "वाहन की जानकारी खोजें"
    },
    "Optional. You can enter and edit vehicle details directly.": {
        "ta": "விருப்பம். வாகன விவரங்களை நேரடியாக உள்ளிட்டு மாற்றலாம்.",
        "kn": "ಐಚ್ಛಿಕ. ನೀವು ವಾಹನದ ವಿವರಗಳನ್ನು ನೇರವಾಗಿ ನಮೂದಿಸಿ ಬದಲಾಯಿಸಬಹುದು.",
        "hi": "वैकल्पिक। आप वाहन की जानकारी खुद भर और बदल सकते हैं।"
    },
    "Sandbox testing only. Use an approved test registration. Returned details are test data.": {
        "ta": "சோதனைக்கு மட்டும். அனுமதிக்கப்பட்ட சோதனை எண்ணைப் பயன்படுத்தவும். இவை சோதனை விவரங்கள்.",
        "kn": "ಪರೀಕ್ಷೆಗೆ ಮಾತ್ರ. ಅನುಮೋದಿತ ಪರೀಕ್ಷಾ ಸಂಖ್ಯೆಯನ್ನು ಬಳಸಿ. ಇವು ಪರೀಕ್ಷಾ ವಿವರಗಳು.",
        "hi": "केवल परीक्षण के लिए। स्वीकृत परीक्षण नंबर डालें। प्राप्त जानकारी परीक्षण के लिए है।"
    },
    "Auto stand or locality (optional)": {
        "ta": "ஆட்டோ நிறுத்தம் அல்லது பகுதி (விருப்பம்)",
        "kn": "ಆಟೋ ನಿಲ್ದಾಣ ಅಥವಾ ಪ್ರದೇಶ (ಐಚ್ಛಿಕ)",
        "hi": "ऑटो स्टैंड या इलाका (वैकल्पिक)"
    },
    "Use my location": {
        "ta": "என் இருப்பிடத்தைப் பயன்படுத்து",
        "kn": "ನನ್ನ ಸ್ಥಳ ಬಳಸಿ",
        "hi": "मेरी लोकेशन इस्तेमाल करें"
    },
    "Data controller:": {
        "ta": "தரவு நிர்வாகி:",
        "kn": "ಡೇಟಾ ನಿಯಂತ್ರಕರು:",
        "hi": "डेटा नियंत्रक:"
    },
    "Purpose:": {
        "ta": "நோக்கம்:",
        "kn": "ಉದ್ದೇಶ:",
        "hi": "उद्देश्य:"
    },
    "Consent version:": {
        "ta": "ஒப்புதல் பதிப்பு:",
        "kn": "ಒಪ್ಪಿಗೆ ಆವೃತ್ತಿ:",
        "hi": "सहमति संस्करण:"
    },
    "I agree to receive Mahindra UDO details on WhatsApp.": {
        "ta": "WhatsApp வழியாக Mahindra UDO விவரங்களைப் பெற ஒப்புக்கொள்கிறேன்.",
        "kn": "WhatsApp ಮೂಲಕ Mahindra UDO ಮಾಹಿತಿ ಪಡೆಯಲು ಒಪ್ಪುತ್ತೇನೆ.",
        "hi": "मैं WhatsApp पर Mahindra UDO की जानकारी पाने के लिए सहमत हूँ।"
    },
    "Submit details": {
        "ta": "விவரங்களை அனுப்பவும்",
        "kn": "ವಿವರಗಳನ್ನು ಸಲ್ಲಿಸಿ",
        "hi": "जानकारी भेजें"
    },
    "Submitting…": {
        "ta": "அனுப்பப்படுகிறது…",
        "kn": "ಸಲ್ಲಿಸಲಾಗುತ್ತಿದೆ…",
        "hi": "भेज रहे हैं…"
    },
    "Mahindra UDO referral": {
        "ta": "Mahindra UDO பரிந்துரை",
        "kn": "Mahindra UDO ಶಿಫಾರಸು",
        "hi": "Mahindra UDO रेफ़रल"
    },
    "invited you to learn about Mahindra UDO. Enter your own details to receive WhatsApp updates.": {
        "ta": "உங்களை Mahindra UDO பற்றி அறிய அழைத்துள்ளார். WhatsApp தகவல்களைப் பெற உங்கள் விவரங்களை உள்ளிடவும்.",
        "kn": "ಅವರು Mahindra UDO ಕುರಿತು ತಿಳಿಯಲು ನಿಮ್ಮನ್ನು ಆಹ್ವಾನಿಸಿದ್ದಾರೆ. WhatsApp ಮಾಹಿತಿ ಪಡೆಯಲು ನಿಮ್ಮ ವಿವರಗಳನ್ನು ನಮೂದಿಸಿ.",
        "hi": "ने आपको Mahindra UDO की जानकारी के लिए आमंत्रित किया है। WhatsApp पर अपडेट पाने के लिए अपनी जानकारी भरें।"
    },
    "I agree to receive these WhatsApp updates.": {
        "ta": "இந்த WhatsApp தகவல்களைப் பெற ஒப்புக்கொள்கிறேன்.",
        "kn": "ಈ WhatsApp ಸಂದೇಶಗಳನ್ನು ಪಡೆಯಲು ಒಪ್ಪುತ್ತೇನೆ.",
        "hi": "मैं ये WhatsApp संदेश पाने के लिए सहमत हूँ।"
    },
    "Details submitted.": {
        "ta": "விவரங்கள் அனுப்பப்பட்டன.",
        "kn": "ವಿವರ ಸಲ್ಲಿಸಲಾಗಿದೆ.",
        "hi": "जानकारी भेज दी गई है।"
    },
    "Thank you for your interest in Mahindra UDO": {
        "ta": "Mahindra UDO மீது ஆர்வம் காட்டியதற்கு நன்றி",
        "kn": "Mahindra UDO ಕುರಿತು ಆಸಕ್ತಿ ತೋರಿದ್ದಕ್ಕೆ ಧನ್ಯವಾದಗಳು",
        "hi": "Mahindra UDO में रुचि के लिए धन्यवाद"
    },
    "Your enquiry has been received by CAI Mahindra": {
        "ta": "CAI Mahindra உங்கள் கோரிக்கையைப் பெற்றுள்ளது",
        "kn": "CAI Mahindra ನಿಮ್ಮ ವಿಚಾರಣೆಯನ್ನು ಸ್ವೀಕರಿಸಿದೆ",
        "hi": "CAI Mahindra को आपकी पूछताछ मिल गई है"
    },
    "A WhatsApp message will arrive shortly.": {
        "ta": "விரைவில் WhatsApp செய்தி வரும்.",
        "kn": "ಶೀಘ್ರದಲ್ಲೇ WhatsApp ಸಂದೇಶ ಬರುತ್ತದೆ.",
        "hi": "जल्द ही WhatsApp संदेश मिलेगा।"
    },
    "Your WhatsApp updates will start when messaging is available.": {
        "ta": "செய்தி சேவை கிடைக்கும்போது WhatsApp தகவல்கள் வரும்.",
        "kn": "ಸಂದೇಶ ಸೇವೆ ಲಭ್ಯವಾದಾಗ WhatsApp ಮಾಹಿತಿ ಬರುತ್ತದೆ.",
        "hi": "सेवा उपलब्ध होने पर WhatsApp संदेश मिलेंगे।"
    },
    "Already registered.": {
        "ta": "ஏற்கனவே பதிவு செய்யப்பட்டது.",
        "kn": "ಈಗಾಗಲೇ ನೋಂದಾಯಿಸಲಾಗಿದೆ.",
        "hi": "पहले से पंजीकृत है।"
    },
    "Number already registered": {
        "ta": "ஏற்கனவே பதிவான எண்",
        "kn": "ಸಂಖ್ಯೆ ಈಗಾಗಲೇ ನೋಂದಾಯಿಸಲಾಗಿದೆ",
        "hi": "नंबर पहले से पंजीकृत है"
    },
    "This WhatsApp number is already registered with CAI Mahindra. No duplicate entry was created.": {
        "ta": "இந்த WhatsApp எண் ஏற்கனவே CAI Mahindra இல் உள்ளது. புதிய பதிவு உருவாக்கப்படவில்லை.",
        "kn": "ಈ WhatsApp ಸಂಖ್ಯೆ ಈಗಾಗಲೇ CAI Mahindra ದಲ್ಲಿ ಇದೆ. ಮತ್ತೊಂದು ದಾಖಲೆ ಸೃಷ್ಟಿಸಿಲ್ಲ.",
        "hi": "यह WhatsApp नंबर CAI Mahindra में पंजीकृत है। दोबारा रिकॉर्ड नहीं बनाया गया।"
    },
    "Referral received": {
        "ta": "பரிந்துரை பெறப்பட்டது",
        "kn": "ಶಿಫಾರಸು ಸ್ವೀಕರಿಸಲಾಗಿದೆ",
        "hi": "रेफ़रल मिल गया"
    },
    "Referral unavailable": {
        "ta": "பரிந்துரை கிடைக்கவில்லை",
        "kn": "ಶಿಫಾರಸು ಲಭ್ಯವಿಲ್ಲ",
        "hi": "रेफ़रल उपलब्ध नहीं है"
    },
    "Thank you. We received your WhatsApp enquiry.": {
        "ta": "நன்றி. உங்கள் WhatsApp கோரிக்கை கிடைத்தது.",
        "kn": "ಧನ್ಯವಾದಗಳು. ನಿಮ್ಮ WhatsApp ವಿಚಾರಣೆ ಸ್ವೀಕರಿಸಿದ್ದೇವೆ.",
        "hi": "धन्यवाद। आपका WhatsApp अनुरोध मिल गया है।"
    },
    "This number could not be registered for this referral.": {
        "ta": "இந்தப் பரிந்துரைக்கு இந்த எண்ணைப் பதிவு செய்ய முடியவில்லை.",
        "kn": "ಈ ಶಿಫಾರಸಿಗೆ ಈ ಸಂಖ್ಯೆಯನ್ನು ನೋಂದಾಯಿಸಲು ಆಗಲಿಲ್ಲ.",
        "hi": "इस रेफ़रल के लिए यह नंबर दर्ज नहीं हो सका।"
    },
    "This referral link is no longer active.": {
        "ta": "பரிந்துரை இணைப்பு செயலிலில்லை.",
        "kn": "ಶಿಫಾರಸು ಲಿಂಕ್ ಸಕ್ರಿಯವಾಗಿಲ್ಲ.",
        "hi": "रेफ़रल लिंक अब सक्रिय नहीं है।"
    },
    "Sales and service help": {
        "ta": "விற்பனை மற்றும் சேவை உதவி",
        "kn": "ಮಾರಾಟ ಮತ್ತು ಸೇವೆ ಸಹಾಯ",
        "hi": "बिक्री और सेवा सहायता"
    },
    "Review the highlighted fields.": {
        "ta": "குறிக்கப்பட்ட இடங்களைச் சரிபார்க்கவும்.",
        "kn": "ಗುರುತಿಸಿದ ವಿವರ ಪರಿಶೀಲಿಸಿ.",
        "hi": "चिह्नित जानकारी जाँचें।"
    },
    "Enter a valid Indian WhatsApp mobile number.": {
        "ta": "சரியான இந்திய WhatsApp எண்ணை உள்ளிடவும்.",
        "kn": "ಸರಿಯಾದ ಭಾರತೀಯ WhatsApp ಸಂಖ್ಯೆ ನಮೂದಿಸಿ.",
        "hi": "सही भारतीय WhatsApp नंबर डालें।"
    },
    "Requesting your location…": {
        "ta": "இருப்பிடம் பெறப்படுகிறது…",
        "kn": "ಸ್ಥಳ ಪಡೆಯಲಾಗುತ್ತಿದೆ…",
        "hi": "लोकेशन मिल रही है…"
    },
    "Refining location…": {
        "ta": "இருப்பிடம் சரிபார்க்கப்படுகிறது…",
        "kn": "ಸ್ಥಳ ಪರಿಶೀಲಿಸಲಾಗುತ್ತಿದೆ…",
        "hi": "लोकेशन जाँच रहे हैं…"
    },
    "Location captured.": {
        "ta": "இருப்பிடம் பெறப்பட்டது.",
        "kn": "ಸ್ಥಳ ಸಿಕ್ಕಿದೆ.",
        "hi": "लोकेशन मिल गई।"
    },
    "Location could not be captured. You can enter a location description.": {
        "ta": "இருப்பிடம் கிடைக்கவில்லை. முகவரியை உள்ளிடலாம்.",
        "kn": "ಸ್ಥಳ ಸಿಗಲಿಲ್ಲ. ವಿಳಾಸ ನಮೂದಿಸಬಹುದು.",
        "hi": "लोकेशन नहीं मिली। पता लिख सकते हैं।"
    },
    "Location permission was denied. Allow location access in your browser/device settings or enter a location description.": {
        "ta": "இருப்பிட அனுமதி இல்லை. அமைப்புகளில் அனுமதிக்கவும் அல்லது முகவரியை உள்ளிடவும்.",
        "kn": "ಸ್ಥಳಕ್ಕೆ ಅನುಮತಿ ಇಲ್ಲ. ಸೆಟ್ಟಿಂಗ್‌ಗಳಲ್ಲಿ ಅನುಮತಿಸಿ ಅಥವಾ ವಿಳಾಸ ನಮೂದಿಸಿ.",
        "hi": "लोकेशन की अनुमति नहीं मिली। सेटिंग में अनुमति दें या पता लिखें।"
    },
    "Location is unavailable on this device. You can enter a location description.": {
        "ta": "இந்தச் சாதனத்தில் இருப்பிடம் கிடைக்கவில்லை. முகவரியை உள்ளிடலாம்.",
        "kn": "ಈ ಸಾಧನದಲ್ಲಿ ಸ್ಥಳ ಲಭ್ಯವಿಲ್ಲ. ವಿಳಾಸ ನಮೂದಿಸಬಹುದು.",
        "hi": "इस डिवाइस पर लोकेशन उपलब्ध नहीं है। पता लिख सकते हैं।"
    },
    "Reading the plate…": {
        "ta": "எண் படிக்கப்படுகிறது…",
        "kn": "ನಂಬರ್ ಓದಲಾಗುತ್ತಿದೆ…",
        "hi": "नंबर पढ़ रहे हैं…"
    },
    "Take a photo or select a plate image first.": {
        "ta": "முதலில் எண் பலகையின் படத்தை எடுக்கவும் அல்லது தேர்ந்தெடுக்கவும்.",
        "kn": "ಮೊದಲು ನಂಬರ್ ಪ್ಲೇಟ್ ಫೋಟೋ ತೆಗೆಯಿರಿ ಅಥವಾ ಆರಿಸಿ.",
        "hi": "पहले प्लेट की फ़ोटो लें या चुनें।"
    },
    "Could not read the plate. Enter the registration number manually.": {
        "ta": "படிக்க முடியவில்லை. எண்ணை நீங்களே உள்ளிடவும்.",
        "kn": "ಓದಲಾಗಲಿಲ್ಲ. ಸಂಖ್ಯೆಯನ್ನು ನೀವೇ ನಮೂದಿಸಿ.",
        "hi": "प्लेट नहीं पढ़ सके। नंबर खुद भरें।"
    },
    "Plate read.": {
        "ta": "எண் படிக்கப்பட்டது.",
        "kn": "ಸಂಖ್ಯೆ ಓದಲಾಗಿದೆ.",
        "hi": "नंबर पढ़ लिया गया।"
    },
    "Plate read. Please enter vehicle details manually.": {
        "ta": "எண் படிக்கப்பட்டது. விவரங்களை நீங்களே உள்ளிடவும்.",
        "kn": "ಸಂಖ್ಯೆ ಓದಲಾಗಿದೆ. ವಾಹನದ ವಿವರ ನೀವೇ ನಮೂದಿಸಿ.",
        "hi": "नंबर पढ़ लिया गया। वाहन की जानकारी खुद भरें।"
    },
    "Looking up vehicle details…": {
        "ta": "வாகன விவரங்களைத் தேடுகிறோம்…",
        "kn": "ವಾಹನದ ವಿವರ ಹುಡುಕುತ್ತಿದ್ದೇವೆ…",
        "hi": "वाहन की जानकारी खोज रहे हैं…"
    },
    "Enter a registration number and allow the optional lookup first.": {
        "ta": "முதலில் எண்ணை உள்ளிட்டு தேட அனுமதிக்கவும்.",
        "kn": "ಮೊದಲು ಸಂಖ್ಯೆ ನಮೂದಿಸಿ ಹುಡುಕಲು ಅನುಮತಿಸಿ.",
        "hi": "पहले नंबर डालें और खोजने की अनुमति दें।"
    },
    "Vehicle lookup is unavailable. Please enter the details manually.": {
        "ta": "தேடல் கிடைக்கவில்லை. விவரங்களை நீங்களே உள்ளிடவும்.",
        "kn": "ಹುಡುಕಾಟ ಲಭ್ಯವಿಲ್ಲ. ಮಾಹಿತಿ ನೀವೇ ನಮೂದಿಸಿ.",
        "hi": "खोज उपलब्ध नहीं है। जानकारी खुद भरें।"
    },
    "Vehicle lookup is busy. Try again later or enter the details manually.": {
        "ta": "பிறகு முயலவும் அல்லது விவரங்களை நீங்களே உள்ளிடவும்.",
        "kn": "ನಂತರ ಪ್ರಯತ್ನಿಸಿ ಅಥವಾ ಮಾಹಿತಿ ನೀವೇ ನಮೂದಿಸಿ.",
        "hi": "बाद में कोशिश करें या जानकारी खुद भरें।"
    },
    "Vehicle details received. Review and edit the fields as needed.": {
        "ta": "விவரங்கள் கிடைத்தன. சரிபார்த்து திருத்தவும்.",
        "kn": "ವಿವರ ಸಿಕ್ಕಿದೆ. ಪರಿಶೀಲಿಸಿ ತಿದ್ದಿ.",
        "hi": "जानकारी मिल गई। जाँचकर सुधारें।"
    },
    "Sandbox test data only. Review the editable fields.": {
        "ta": "சோதனை விவரங்கள் மட்டும். சரிபார்க்கவும்.",
        "kn": "ಪರೀಕ್ಷಾ ವಿವರ ಮಾತ್ರ. ಪರಿಶೀಲಿಸಿ.",
        "hi": "केवल परीक्षण की जानकारी है। जाँच लें।"
    },
    "No vehicle details found. Please enter the details manually.": {
        "ta": "வாகன விவரங்கள் கிடைக்கவில்லை. நீங்களே உள்ளிடவும்.",
        "kn": "ವಾಹನದ ವಿವರ ಸಿಗಲಿಲ್ಲ. ನೀವೇ ನಮೂದಿಸಿ.",
        "hi": "वाहन की जानकारी नहीं मिली। खुद भरें।"
    },
    "Check the registration number and try again.": {
        "ta": "எண்ணைச் சரிபார்த்து மீண்டும் முயற்சிக்கவும்.",
        "kn": "ಸಂಖ್ಯೆ ಪರಿಶೀಲಿಸಿ ಮತ್ತೆ ಪ್ರಯತ್ನಿಸಿ.",
        "hi": "नंबर जाँचकर फिर कोशिश करें।"
    },
    "You can allow a vehicle lookup or enter the details manually.": {
        "ta": "தேட அனுமதிக்கவும் அல்லது நீங்களே உள்ளிடவும்.",
        "kn": "ಹುಡುಕಲು ಅನುಮತಿಸಿ ಅಥವಾ ನೀವೇ ನಮೂದಿಸಿ.",
        "hi": "खोज की अनुमति दें या खुद भरें।"
    },
    "Enter a valid 10-digit Indian WhatsApp number.": {
        "ta": "சரியான 10 இலக்க இந்திய WhatsApp எண்ணை உள்ளிடவும்.",
        "kn": "ಸರಿಯಾದ 10 ಅಂಕಿಯ ಭಾರತೀಯ WhatsApp ಸಂಖ್ಯೆ ನಮೂದಿಸಿ.",
        "hi": "सही 10 अंकों का भारतीय WhatsApp नंबर डालें।"
    },
    "Note: This registration number already appears on an existing enquiry. You can still submit if another driver uses this vehicle.": {
        "ta": "இந்த எண் முன்பே உள்ளது. வேறு ஓட்டுநர் இந்த வாகனத்தைப் பயன்படுத்தினால் தொடரலாம்.",
        "kn": "ಈ ಸಂಖ್ಯೆ ಈಗಾಗಲೇ ಇದೆ. ಇನ್ನೊಬ್ಬ ಚಾಲಕರು ಈ ವಾಹನ ಬಳಸಿದರೆ ಮುಂದುವರಿಸಿ.",
        "hi": "यह नंबर पहले से है। कोई और चालक यह वाहन चलाता है तो जानकारी भेज सकते हैं।"
    },
    "The photo is too large. Try a closer photo or enter the registration number manually.": {
        "ta": "படம் மிகப் பெரியது. அருகில் படம் எடுக்கவும் அல்லது எண்ணை உள்ளிடவும்.",
        "kn": "ಚಿತ್ರ ತುಂಬ ದೊಡ್ಡದು. ಹತ್ತಿರದಿಂದ ತೆಗೆಯಿರಿ ಅಥವಾ ಸಂಖ್ಯೆ ನಮೂದಿಸಿ.",
        "hi": "फ़ोटो बहुत बड़ी है। पास से फ़ोटो लें या नंबर खुद भरें।"
    },
    "Plate photo or registration changed. Check your entries before reading again.": {
        "ta": "படம் அல்லது எண் மாறியுள்ளது. சரிபார்க்கவும்.",
        "kn": "ಚಿತ್ರ ಅಥವಾ ಸಂಖ್ಯೆ ಬದಲಾಗಿದೆ. ಪರಿಶೀಲಿಸಿ.",
        "hi": "फ़ोटो या नंबर बदल गया है। जाँच लें।"
    },
    "Registration or permission changed. Check your entries before looking up again.": {
        "ta": "எண் அல்லது அனுமதி மாறியுள்ளது. சரிபார்க்கவும்.",
        "kn": "ಸಂಖ್ಯೆ ಅಥವಾ ಅನುಮತಿ ಬದಲಾಗಿದೆ. ಪರಿಶೀಲಿಸಿ.",
        "hi": "नंबर या अनुमति बदल गई है। जाँच लें।"
    },
    "Please check the registration number and enter vehicle details manually.": {
        "ta": "எண்ணைச் சரிபார்த்து விவரங்களை நீங்களே உள்ளிடவும்.",
        "kn": "ಸಂಖ್ಯೆ ಪರಿಶೀಲಿಸಿ ಮಾಹಿತಿ ನೀವೇ ನಮೂದಿಸಿ.",
        "hi": "नंबर जाँचें और जानकारी खुद भरें।"
    },
    "Enter the registration number manually.": {
        "ta": "எண்ணை நீங்களே உள்ளிடவும்.",
        "kn": "ಸಂಖ್ಯೆಯನ್ನು ನೀವೇ ನಮೂದಿಸಿ.",
        "hi": "नंबर खुद भरें।"
    },
    "A single registration number could not be read. Try a clearer photo or enter it manually.": {
        "ta": "தனியாக ஓர் எண்ணைப் படிக்க முடியவில்லை. தெளிவான படத்தை எடுக்கவும் அல்லது எண்ணை உள்ளிடவும்.",
        "kn": "ಒಂದು ಸಂಖ್ಯೆ ಓದಲು ಸಾಧ್ಯವಾಗಲಿಲ್ಲ. ಸ್ಪಷ್ಟ ಚಿತ್ರ ತೆಗೆಯಿರಿ ಅಥವಾ ನೀವೇ ನಮೂದಿಸಿ.",
        "hi": "एक नंबर नहीं पढ़ पाए। साफ़ फ़ोटो लें या खुद भरें।"
    },
    "QR link unavailable.": {
        "ta": "QR இணைப்பு கிடைக்கவில்லை.",
        "kn": "QR ಲಿಂಕ್ ಲಭ್ಯವಿಲ್ಲ.",
        "hi": "QR लिंक उपलब्ध नहीं है।"
    },
    "This QR code is no longer active": {
        "ta": "இந்த QR குறியீடு இப்போது செயலிலில்லை",
        "kn": "ಈ QR ಕೋಡ್ ಈಗ ಸಕ್ರಿಯವಾಗಿಲ್ಲ",
        "hi": "यह QR कोड अब सक्रिय नहीं है"
    },
    "The link may have expired or been replaced. Please ask the CAI Mahindra representative to show a fresh QR code and scan again.": {
        "ta": "இணைப்பு காலாவதியாகி இருக்கலாம் அல்லது மாற்றப்பட்டிருக்கலாம். CAI Mahindra பிரதிநிதியிடம் புதிய QR குறியீட்டைக் கேட்டு ஸ்கேன் செய்யவும்.",
        "kn": "ಲಿಂಕ್ ಅವಧಿ ಮುಗಿದಿರಬಹುದು ಅಥವಾ ಬದಲಾಗಿರಬಹುದು. CAI Mahindra ಪ್ರತಿನಿಧಿಯಿಂದ ಹೊಸ QR ಕೋಡ್ ಪಡೆದು ಸ್ಕ್ಯಾನ್ ಮಾಡಿ.",
        "hi": "लिंक की अवधि खत्म हो गई होगी या इसे बदला गया होगा। CAI Mahindra प्रतिनिधि से नया QR कोड लेकर स्कैन करें।"
    },
    "Temporarily unavailable.": {
        "ta": "தற்காலிகமாக கிடைக்கவில்லை.",
        "kn": "ತಾತ್ಕಾಲಿಕವಾಗಿ ಲಭ್ಯವಿಲ್ಲ.",
        "hi": "अभी उपलब्ध नहीं है।"
    },
    "Lead capture is currently unavailable": {
        "ta": "இப்போது பதிவு செய்ய முடியாது",
        "kn": "ಸದ್ಯ ನೋಂದಣಿ ಸಾಧ್ಯವಿಲ್ಲ",
        "hi": "अभी पंजीकरण उपलब्ध नहीं है"
    },
    "This form is not accepting submissions right now because consent terms are not yet active. Please check with the CAI Mahindra representative.": {
        "ta": "ஒப்புதல் விதிகள் இன்னும் செயல்படவில்லை. CAI Mahindra பிரதிநிதியிடம் கேட்கவும்.",
        "kn": "ಒಪ್ಪಿಗೆ ನಿಯಮಗಳು ಇನ್ನೂ ಸಕ್ರಿಯವಾಗಿಲ್ಲ. CAI Mahindra ಪ್ರತಿನಿಧಿಯನ್ನು ಸಂಪರ್ಕಿಸಿ.",
        "hi": "सहमति की शर्तें अभी सक्रिय नहीं हैं। CAI Mahindra प्रतिनिधि से संपर्क करें।"
    },
    "Could not submit form.": {
        "ta": "படிவத்தை அனுப்ப முடியவில்லை.",
        "kn": "ಫಾರ್ಮ್ ಸಲ್ಲಿಸಲು ಸಾಧ್ಯವಾಗಲಿಲ್ಲ.",
        "hi": "फ़ॉर्म नहीं भेजा जा सका।"
    },
    "Please scan and try again": {
        "ta": "மீண்டும் ஸ்கேன் செய்து முயற்சிக்கவும்",
        "kn": "ಮತ್ತೆ ಸ್ಕ್ಯಾನ್ ಮಾಡಿ ಪ್ರಯತ್ನಿಸಿ",
        "hi": "दोबारा स्कैन करके कोशिश करें"
    },
    "Start fresh form": {
        "ta": "புதிய படிவத்தைத் திறக்கவும்",
        "kn": "ಹೊಸ ಫಾರ್ಮ್ ತೆರೆಯಿರಿ",
        "hi": "नया फ़ॉर्म खोलें"
    },
    "Select an active auto stand.": {
        "ta": "செயலில் உள்ள நிறுத்தத்தைத் தேர்வுசெய்க.",
        "kn": "ಸಕ್ರಿಯ ಆಟೋ ನಿಲ್ದಾಣ ಆರಿಸಿ.",
        "hi": "सक्रिय ऑटो स्टैंड चुनें।"
    },
    "This submission key has already been used.": {
        "ta": "இந்தப் படிவம் ஏற்கனவே அனுப்பப்பட்டது.",
        "kn": "ಈ ಫಾರ್ಮ್ ಈಗಾಗಲೇ ಸಲ್ಲಿಸಲಾಗಿದೆ.",
        "hi": "यह फ़ॉर्म पहले ही भेजा गया है।"
    },
    "This submission key has already been used with different details.": {
        "ta": "இந்தப் படிவம் வேறு விவரங்களுடன் ஏற்கனவே அனுப்பப்பட்டது.",
        "kn": "ಈ ಫಾರ್ಮ್ ಬೇರೆ ವಿವರಗಳೊಂದಿಗೆ ಈಗಾಗಲೇ ಸಲ್ಲಿಸಲಾಗಿದೆ.",
        "hi": "यह फ़ॉर्म अलग जानकारी के साथ पहले ही भेजा गया है।"
    },
    "Referral capture is temporarily unavailable.": {
        "ta": "பரிந்துரை பதிவு தற்போது கிடைக்கவில்லை.",
        "kn": "ಶಿಫಾರಸು ನೋಂದಣಿ ಸದ್ಯ ಲಭ್ಯವಿಲ್ಲ.",
        "hi": "रेफ़रल पंजीकरण अभी उपलब्ध नहीं है।"
    },
    "The consent wording changed. Open your original referral link again.": {
        "ta": "ஒப்புதல் உரை மாறியது. பரிந்துரை இணைப்பை மீண்டும் திறக்கவும்.",
        "kn": "ಒಪ್ಪಿಗೆ ಪಠ್ಯ ಬದಲಾಗಿದೆ. ಮೂಲ ಶಿಫಾರಸು ಲಿಂಕ್ ಮತ್ತೆ ತೆರೆಯಿರಿ.",
        "hi": "सहमति का पाठ बदल गया है। मूल रेफ़रल लिंक फिर खोलें।"
    },
    "Unable to check your referral. Review the details and try again.": {
        "ta": "பரிந்துரையைச் சரிபார்க்க முடியவில்லை. விவரங்களைச் சரிபார்த்து மீண்டும் முயலவும்.",
        "kn": "ಶಿಫಾರಸು ಪರಿಶೀಲಿಸಲು ಆಗಲಿಲ್ಲ. ವಿವರ ಪರಿಶೀಲಿಸಿ ಮತ್ತೆ ಪ್ರಯತ್ನಿಸಿ.",
        "hi": "रेफ़रल जाँच नहीं पाए। जानकारी जाँचकर फिर कोशिश करें।"
    },
    "Unable to check your referral. Reconnect and try again.": {
        "ta": "இணையத்தில் இணைந்து மீண்டும் முயற்சிக்கவும்.",
        "kn": "ಮತ್ತೆ ಇಂಟರ್ನೆಟ್ ಸಂಪರ್ಕಿಸಿ ಪ್ರಯತ್ನಿಸಿ.",
        "hi": "इंटरनेट से जुड़कर फिर कोशिश करें।"
    }
};
    const originals = new Map();
    const form = picker.form;
    const busy = form?.dataset.busyLabel;
    const text = (original) => translations[original]?.[picker.value] ?? original;

    function translate(node) {
        if (node.nodeType !== Node.TEXT_NODE) return;
        const original = originals.get(node) ?? node.nodeValue;
        const key = original.trim();
        const prefix = 'Plate read.';
        const keys = !Object.hasOwn(translations, key) && key.startsWith(prefix + ' ')
            ? [prefix, key.slice(prefix.length + 1)] : [key];
        if (!keys.some(part => Object.hasOwn(translations, part))) return;
        originals.set(node, original);
        const value = original.replace(key, () => keys.map(text).join(' '));
        if (value !== node.nodeValue) node.nodeValue = value;
    }

    const consentNotice = form?.querySelector('[data-consent-notice]');
    const notices = consentNotice ? JSON.parse(consentNotice.dataset.consentNotice) : null;
    const lookupNotice = form?.querySelector('[data-lookup-provider]');
    const lookupOriginal = lookupNotice?.textContent;
    const invitation = document.querySelector('[data-inviter]');
    const invitationText = invitation?.textContent.slice(invitation.dataset.inviter.length + 1);
    function apply() {
        if (invitation) invitation.textContent = invitation.dataset.inviter + ' ' + text(invitationText);
        document.documentElement.lang = picker.value;
        if (busy) form.dataset.busyLabel = text(busy);

        if (lookupNotice) {
            const provider = lookupNotice.dataset.lookupProvider;
            lookupNotice.textContent = text(lookupOriginal.replace(provider, ':provider')).replace(':provider', () => provider);
        }

        const notice = notices?.[picker.value] ?? notices?.en;
        if (consentNotice && notice) {
            const id = consentNotice.querySelector('[name="consent_text_id"]');
            if (id.value !== String(notice.id)) {
                form.elements.namedItem('consent').checked = false;
                id.value = notice.id;
            }
            consentNotice.querySelector('[data-consent-controller]').textContent = notice.controller_name;
            for (const field of ['purpose', 'body', 'version']) {
                const element = consentNotice.querySelector('[data-consent-' + field + ']');
                if (element) {
                    element.textContent = notice[field];
                    element.lang = notice.language;
                }
            }
        }
        document.querySelector('[data-language-note]').hidden = !form || picker.value === 'en';
        const labels = [
            'h1', 'h2', 'label', 'label > span:not([data-lookup-provider])', 'button', 'small', '.field-help',
            '.field-error', '.consent-meta strong', '[data-driver-copy]', '.guest-header a', '.actions a',
            'option[value=""]', 'option[value="__other__"]', '.feedback strong', '.feedback li',
            'select:not([name="stand_id"]):not([name="driver_vehicle_details[brand]"]) option',
        ];
        document.querySelectorAll(labels.join(',')).forEach(element => element.childNodes.forEach(translate));
        for (const [node] of originals) {
            if (node.isConnected) translate(node);
            else originals.delete(node);
        }
    }

    // Intake and referral requests update their status after the form has rendered.
    const observer = new MutationObserver(records => {
        for (const record of records) record.addedNodes.forEach(translate);
    });
    document.querySelectorAll('form [role="status"], [data-referral-error]').forEach(element => {
        observer.observe(element, {childList: true});
    });
    picker.addEventListener('change', apply);
    window.addEventListener('pageshow', apply);
    apply();
})();
